<?php

namespace App\Http\Controllers;

use App\Models\ExportOrder;
use App\Models\ImportOrder;
use App\Models\Invoice;
use App\Models\InvoiceDeleteRequest;
use App\Models\OrderContainer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    private const SUPPLEMENTARY_SECTIONS = ['Reimbursement', 'Detail Invoice'];

    public function index()
    {
        $invoices = Invoice::with('deleteRequest')
            ->orderBy('created_at', 'desc')
            ->get();

        $invoices->where('order_type', 'import')->load('importOrder');
        $invoices->where('order_type', '!=', 'import')->load('exportOrder');

        return view('invoices.index', compact('invoices'));
    }

    public function create(Request $request)
    {
        $usedImportIds = Invoice::where('order_type', 'import')->select('order_id');
        $usedExportIds = Invoice::where('order_type', 'export')->select('order_id');

        $importOrders = ImportOrder::with('customer')
            ->whereNotIn('id', $usedImportIds)
            ->orderBy('import_order_number')->get();
        $exportOrders = ExportOrder::with('customer')
            ->whereNotIn('id', $usedExportIds)
            ->orderBy('export_order_number')->get();

        $billed = $this->billedCombinePairs();
        foreach ([$importOrders, $exportOrders] as $orders) {
            $orders->load(['containers' => fn ($query) => $query
                ->withExists('comboCombinations')->with('combineCombinations:id,combine_with_container_id')
                ->orderBy('container_group')->orderBy('id')]);

            foreach ($orders as $order) {
                $order->trucking_items = $this->truckingItems($order->containers, $billed);
                $order->container_timing = OrderContainer::timingSummary(
                    $order->containers,
                    $order->detention_deadline ?? $order->demurrage_date,
                );
                $order->unsetRelation('containers');
            }
        }

        $selectedOrderType = $request->query('order_type');
        $selectedOrderId = $request->query('order_id');

        return view('invoices.create', compact('importOrders', 'exportOrders', 'selectedOrderType', 'selectedOrderId'));
    }

    private function billedCombinePairs(): array
    {
        $billed = [];
        foreach (Invoice::select('id', 'nota_number', 'sections')->orderBy('id')->cursor() as $invoice) {
            foreach ($invoice->getSectionsArray()[2]['items'] ?? [] as $item) {
                if ((float) ($item['amount'] ?? 0) <= 0) {
                    continue;
                }
                foreach ($item['combine_pairs'] ?? [] as $pair) {
                    $billed[$pair] ??= ['id' => $invoice->id, 'nota_number' => $invoice->nota_number];
                }
            }
        }

        return $billed;
    }

    private function truckingItems($containers, array $billed): array
    {
        return $containers->map(function (OrderContainer $container) use ($billed) {
            $partners = $container->combineCombinations->pluck('id');
            if ($container->combine_with_container_id) {
                $partners->push($container->combine_with_container_id);
            }
            $pairs = $partners->unique()->map(function ($partner) use ($container) {
                return min($container->id, $partner) . ':' . max($container->id, $partner);
            })->values()->all();
            $references = array_intersect_key($billed, array_flip($pairs));
            $reference = collect($references)->sortBy('id')->first();

            return [
                'id' => $container->id,
                'type' => trim($container->container_size . ' ' . $container->container_type),
                'combo' => $container->combo_with || $container->combo_combinations_exists,
                'pairs' => $pairs,
                'billed_invoice_id' => $reference['id'] ?? null,
                'billed_nota_number' => $reference['nota_number'] ?? null,
            ];
        })->groupBy(fn ($row) => json_encode([$row['type'], $row['combo'], (bool) $row['pairs'], $row['billed_invoice_id']]))
            ->map(function ($rows) {
                $first = $rows->first();
                $reference = $first['billed_invoice_id'];
                $label = $first['type'] . ' × ' . $rows->count()
                    . ($first['combo'] ? ' [Combo]' : '')
                    . ($first['pairs'] ? ' [Combine]' : '');

                return [
                    'key' => $rows->pluck('id')->sort()->implode(','),
                    'label' => $label,
                    'amount' => $reference ? 0 : '',
                    'billed_invoice_id' => $reference,
                    'billed_nota_number' => $first['billed_nota_number'],
                    'combine_pairs' => $rows->pluck('pairs')->flatten()->unique()->values()->all(),
                ];
            })->values()->all();
    }

    private function newInvoiceSections(Request $request, $order): array
    {
        $sections = $request->sections;
        $items = $this->orderTruckingItems($order);
        if (!$items) {
            $sections[2]['items'] = array_map(
                fn ($item) => ['label' => $item['label'], 'amount' => $item['amount']],
                $sections[2]['items']
            );
            return $sections;
        }

        $submitted = collect($sections[2]['items'] ?? [])->keyBy('key');
        foreach ($items as &$item) {
            $input = $submitted->get($item['key']);
            if (!$input) {
                throw ValidationException::withMessages(['sections.2.items' => 'Data Trucking berubah. Pilih ulang order sebelum menyimpan invoice.']);
            }
            if ($item['billed_invoice_id'] && (string) ($input['billed_invoice_id'] ?? '') !== (string) $item['billed_invoice_id']) {
                throw ValidationException::withMessages(['sections.2.items' => 'Status tagihan Combine berubah. Periksa kembali Nota No dan nominal Trucking.']);
            }
            $item['amount'] = $input['amount'];
        }
        unset($item);
        $sections[2]['items'] = $items;

        return $sections;
    }

    private function orderTruckingItems($order): array
    {
        if (!$order) {
            return [];
        }

        $containers = $order->containers()->withExists('comboCombinations')
            ->with('combineCombinations:id,combine_with_container_id')
            ->orderBy('container_group')->orderBy('id')->get();

        return $this->truckingItems($containers, $this->billedCombinePairs());
    }

    public function store(Request $request)
    {
        $request->validate([
            'order_type'              => 'required|in:import,export',
            'order_id'                => 'required|integer',
            'invoice_title'           => 'required|string|max:255',
            'vessel_name'             => 'nullable|string|max:255',
            'vessel_date'             => 'nullable|string|max:255',
            'destination'             => 'nullable|string|max:255',
            'party_display'           => 'nullable|string|max:255',
            'product_name'            => 'nullable|string|max:255',
            'tonage'                  => 'nullable|string|max:255',
            'merk'                    => 'nullable|string|max:255',
            'container_display'       => 'nullable|string|max:255',
            'sections'                => 'required|array|min:3|max:3',
            'sections.*.name'         => 'required|string|max:255',
            'sections.*.items'        => 'required|array|min:1',
            'sections.*.items.*.label' => 'required|string|max:255',
            'sections.*.items.*.amount' => 'required|numeric|min:0',
            'panjar'                  => 'nullable|numeric|min:0',
            'include_tax'             => 'nullable|boolean',
            'tax_percentage'          => 'nullable|numeric|min:0|max:100',
            'taxable_sections'        => 'nullable|array',
            'taxable_sections.*'      => 'integer|min:0|max:2',
            'show_notes'              => 'sometimes|boolean',
        ]);

        if ($request->order_type === 'import') {
            $exists = ImportOrder::where('id', $request->order_id)->exists();
        } else {
            $exists = ExportOrder::where('id', $request->order_id)->exists();
        }

        if (!$exists) {
            return back()->withErrors(['order_id' => 'Order tidak ditemukan.'])->withInput();
        }

        $nota = Invoice::generateNotaNumber($request->order_type, $request->order_id);

        $attributes = [
            'order_type'        => $request->order_type,
            'order_id'          => $request->order_id,
            'nota_number'       => $nota['nota'],
            'invoice_title'     => $request->invoice_title,
            'invoice_type'      => 'invoice',
            'vessel_name'       => $request->vessel_name,
            'vessel_date'       => $request->vessel_date,
            'destination'       => $request->destination,
            'party_display'     => $request->party_display,
            'product_name'      => $request->product_name,
            'tonage'            => $request->tonage,
            'merk'              => $request->merk,
            'container_display' => $request->container_display,
            'revision'          => $nota['revision'],
            'panjar'            => $request->panjar ?? 0,
            'include_tax'       => $request->boolean('include_tax'),
            'tax_percentage'    => $request->tax_percentage ?? 1.1,
            'taxable_sections'  => $request->taxable_sections ?? [],
            'show_notes'        => $request->boolean('show_notes'),
            'created_by'        => auth()->id(),
        ];
        $invoice = DB::transaction(function () use ($request, $attributes) {
            OrderContainer::whereNotNull('combine_with_container_id')->orderBy('id')->lockForUpdate()->get(['id']);
            $order = $request->order_type === 'import'
                ? ImportOrder::findOrFail($request->order_id)
                : ExportOrder::findOrFail($request->order_id);

            return Invoice::create($attributes + ['sections' => $this->newInvoiceSections($request, $order)]);
        });

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice berhasil dibuat!');
    }

    public function show(Invoice $invoice)
    {
        $invoice->order;
        return view('invoices.show', compact('invoice'));
    }

    public function edit(Invoice $invoice)
    {
        $invoice->order;
        return view('invoices.edit', compact('invoice'));
    }

    public function update(Request $request, Invoice $invoice)
    {
        $isSupplementary = $invoice->isSupplementary();
        $rules = [
            'invoice_title'           => 'required|string|max:255',
            'vessel_name'             => 'nullable|string|max:255',
            'vessel_date'             => 'nullable|string|max:255',
            'destination'             => 'nullable|string|max:255',
            'party_display'           => 'nullable|string|max:255',
            'product_name'            => 'nullable|string|max:255',
            'tonage'                  => 'nullable|string|max:255',
            'merk'                    => 'nullable|string|max:255',
            'container_display'       => 'nullable|string|max:255',
            'sections'                => 'required|array|min:3|max:3',
            'sections.*.name'         => 'required|string|max:255',
            'sections.*.items'        => 'required|array|min:1',
            'sections.*.items.*.label' => 'required|string|max:255',
            'sections.*.items.*.amount' => 'required|numeric|min:0',
            'panjar'                  => 'nullable|numeric|min:0',
            'include_tax'             => 'nullable|boolean',
            'tax_percentage'          => 'nullable|numeric|min:0|max:100',
            'taxable_sections'        => 'nullable|array',
            'taxable_sections.*'      => 'integer|min:0|max:2',
            'show_notes'              => 'sometimes|boolean',
        ];
        $request->validate($isSupplementary ? array_replace($rules, $this->supplementarySectionRules()) : $rules);

        $attributes = [
            'invoice_title'     => $request->invoice_title,
            'vessel_name'       => $request->vessel_name,
            'vessel_date'       => $request->vessel_date,
            'destination'       => $request->destination,
            'party_display'     => $request->party_display,
            'product_name'      => $request->product_name,
            'tonage'            => $request->tonage,
            'merk'              => $request->merk,
            'container_display' => $request->container_display,
            'panjar'            => $request->panjar ?? 0,
            'include_tax'       => $request->boolean('include_tax'),
            'tax_percentage'    => $request->tax_percentage ?? 1.1,
            'taxable_sections'  => $request->taxable_sections ?? [],
            'show_notes'        => $request->boolean('show_notes', $invoice->show_notes ?? false),
        ];

        DB::transaction(function () use ($request, $invoice, $attributes, $isSupplementary) {
            $current = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $sections = $isSupplementary
                ? $this->supplementarySections($request)
                : $request->sections;
            $savedSections = $current->getSectionsArray();

            foreach ($sections as $index => $section) {
                if (count($section['items']) !== count($savedSections[$index]['items'] ?? [])) {
                    throw ValidationException::withMessages([
                        'sections' => 'Edit invoice hanya dapat mengubah item yang sudah ada.',
                    ]);
                }
            }

            $current->update($attributes + [
                'sections' => $isSupplementary ? $sections : $this->updatedOriginalSections($sections, $current),
                'nota_number' => $current->nextEditedNotaNumber(),
            ]);
        });

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice berhasil diupdate!');
    }

    private function updatedOriginalSections(array $sections, Invoice $invoice): array
    {
        $sections[2]['items'] = array_map(
            fn ($item) => ['label' => $item['label'], 'amount' => $item['amount']],
            $sections[2]['items']
        );
        foreach ($invoice->getSectionsArray()[2]['items'] ?? [] as $index => $saved) {
            if (empty($saved['key'])) {
                continue;
            }
            $input = $sections[2]['items'][$index] ?? [];
            if (!array_key_exists('amount', $input)) {
                throw ValidationException::withMessages(['sections.2.items' => 'Baris Trucking tidak boleh dihapus.']);
            }
            $saved['amount'] = $input['amount'];
            $sections[2]['items'][$index] = $saved;
        }

        return $sections;
    }

    /**
     * Show form to create susulan invoice
     */
    public function createSusulan(Invoice $invoice)
    {
        $invoice->order;

        return view('invoices.edit', [
            'invoice'    => $invoice,
            'isSusulan' => true,
        ]);
    }

    /**
     * Store susulan invoice
     */
    public function storeSusulan(Request $request, Invoice $invoice)
    {
        $request->validate([
            'invoice_title'           => 'required|string|max:255',
            'vessel_name'             => 'nullable|string|max:255',
            'vessel_date'             => 'nullable|string|max:255',
            'destination'             => 'nullable|string|max:255',
            'party_display'           => 'nullable|string|max:255',
            'product_name'            => 'nullable|string|max:255',
            'tonage'                  => 'nullable|string|max:255',
            'merk'                    => 'nullable|string|max:255',
            'container_display'       => 'nullable|string|max:255',
            'panjar'                  => 'nullable|numeric|min:0',
            'include_tax'             => 'nullable|boolean',
            'tax_percentage'          => 'nullable|numeric|min:0|max:100',
            'taxable_sections'        => 'nullable|array',
            'show_notes'              => 'sometimes|boolean',
            ...$this->supplementarySectionRules(),
        ]);

        $sections = $this->supplementarySections($request);

        $attributes = [
            'order_type'        => $invoice->order_type,
            'order_id'          => $invoice->order_id,
            'invoice_title'     => $request->invoice_title,
            'invoice_type'      => 'invoice',
            'vessel_name'       => $request->vessel_name,
            'vessel_date'       => $request->vessel_date,
            'destination'       => $request->destination,
            'party_display'     => $request->party_display,
            'product_name'      => $request->product_name,
            'tonage'            => $request->tonage,
            'merk'              => $request->merk,
            'container_display' => $request->container_display,
            'panjar'            => $request->panjar ?? 0,
            'include_tax'       => $request->boolean('include_tax'),
            'tax_percentage'    => $request->tax_percentage ?? 1.1,
            'taxable_sections'  => $request->taxable_sections ?? [],
            'show_notes'        => $request->boolean('show_notes'),
            'created_by'        => auth()->id(),
        ];
        $newInvoice = DB::transaction(function () use ($invoice, $attributes, $sections) {
            $isImport = $invoice->order_type === 'import';
            $order = ($isImport ? ImportOrder::query() : ExportOrder::query())
                ->lockForUpdate()->findOrFail($invoice->order_id);
            $baseNumber = $isImport ? $order->import_order_number : $order->export_order_number;
            $pattern = '~^'.preg_quote($baseNumber, '~').'/S([1-9][0-9]*)(?:/[A-Z]+)?$~';
            $nextNumber = Invoice::where('order_type', $invoice->order_type)
                ->where('order_id', $invoice->order_id)
                ->lockForUpdate()->pluck('nota_number')
                ->max(fn ($number) => preg_match($pattern, $number ?? '', $match) ? (int) $match[1] : 0) + 1;

            return Invoice::create($attributes + [
                'nota_number' => $baseNumber.'/S'.$nextNumber,
                'revision' => $nextNumber,
                'sections' => $sections,
            ]);
        });

        return redirect()->route('invoices.show', $newInvoice)
            ->with('success', 'Invoice Susulan berhasil dibuat! Nota: ' . $newInvoice->nota_number);
    }

    private function supplementarySectionRules(): array
    {
        return [
            'sections' => 'required|array:0,1',
            'sections.*' => 'array',
            'sections.*.name' => 'nullable|string|max:255',
            'sections.*.items' => 'sometimes|array',
            'sections.*.items.*' => 'array',
            'sections.*.items.*.label' => 'nullable|required_with:sections.*.items.*.amount|string|max:255',
            'sections.*.items.*.amount' => 'nullable|required_with:sections.*.items.*.label|numeric|min:0',
            'taxable_sections.*' => 'integer|in:1',
        ];
    }

    private function supplementarySections(Request $request): array
    {
        $sections = [];
        foreach (self::SUPPLEMENTARY_SECTIONS as $index => $name) {
            $items = [];
            foreach ($request->input("sections.$index.items", []) as $item) {
                if (filled($item['label'] ?? null)) {
                    $items[] = ['label' => $item['label'], 'amount' => $item['amount']];
                }
            }
            $sections[] = ['name' => $name, 'items' => $items];
        }

        if (!$sections[0]['items'] && !$sections[1]['items']) {
            throw ValidationException::withMessages(['sections' => 'Isi minimal satu item Reimbursement atau Detail Invoice.']);
        }

        return $sections;
    }

    /**
     * Request to delete an invoice (requires owner approval)
     */
    public function requestDelete(Request $request, Invoice $invoice)
    {
        $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        // Check if there's already a pending request
        $existingRequest = InvoiceDeleteRequest::where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->first();

        if ($existingRequest) {
            return back()->withErrors(['error' => 'Request hapus sudah ada dan sedang menunggu persetujuan.']);
        }

        InvoiceDeleteRequest::create([
            'invoice_id'    => $invoice->id,
            'requested_by'  => auth()->id(),
            'status'        => 'pending',
            'review_notes'  => $request->reason,
        ]);

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Request hapus invoice telah dikirim ke Owner untuk persetujuan.');
    }

    /**
     * Cancel delete request
     */
    public function cancelDeleteRequest(Invoice $invoice)
    {
        $deleteRequest = InvoiceDeleteRequest::where('invoice_id', $invoice->id)
            ->where('requested_by', auth()->id())
            ->where('status', 'pending')
            ->first();

        if (!$deleteRequest) {
            return back()->withErrors(['error' => 'Request hapus tidak ditemukan.']);
        }

        $deleteRequest->update(['status' => 'cancelled']);

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Request hapus invoice berhasil dibatalkan.');
    }

    public function destroy(Invoice $invoice)
    {
        $invoice->delete();
        return redirect()->route('invoices.index')
            ->with('success', 'Invoice berhasil dihapus!');
    }

    public function generatePdf(Request $request, Invoice $invoice)
    {
        $invoice->order;

        $sectionIndices = $request->query('sections');
        if ($sectionIndices !== null) {
            $sectionIndices = array_map('intval', explode(',', $sectionIndices));
        }

        $pdf = Pdf::loadView('invoices.pdf', [
            'invoice'        => $invoice,
            'sectionIndices' => $sectionIndices,
        ]);

        $pdf->setPaper('A4', 'portrait');

        $safeFilename = str_replace(['/', '\\'], '-', $invoice->nota_number ?? 'invoice');

        return $pdf->stream("Invoice-{$safeFilename}.pdf");
    }

    // ============================================================
    // OWNER APPROVAL METHODS
    // ============================================================

    /**
     * List all pending delete requests (Owner only)
     */
    public function deleteRequests()
    {
        $requests = InvoiceDeleteRequest::with(['invoice', 'requester'])
            ->where('status', 'pending')
            ->orderBy('created_at', 'desc')
            ->get();

        return view('invoices.delete-requests', compact('requests'));
    }

    /**
     * Approve delete request (Owner only)
     */
    public function approveDelete(Request $request, InvoiceDeleteRequest $deleteRequest)
    {
        $request->validate([
            'notes' => 'nullable|string|max:500',
        ]);

        $invoice = $deleteRequest->invoice;

        $deleteRequest->update([
            'status'       => 'approved',
            'reviewed_by'  => auth()->id(),
            'review_notes' => $request->notes,
        ]);

        // Delete the invoice
        $invoice->delete();

        return redirect()->route('invoices.delete-requests')
            ->with('success', 'Invoice berhasil dihapus setelah persetujuan Owner.');
    }

    /**
     * Reject delete request (Owner only)
     */
    public function rejectDelete(Request $request, InvoiceDeleteRequest $deleteRequest)
    {
        $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $deleteRequest->update([
            'status'           => 'cancelled',
            'reviewed_by'      => auth()->id(),
            'rejection_reason' => $request->reason,
        ]);

        return redirect()->route('invoices.delete-requests')
            ->with('success', 'Request hapus invoice ditolak.');
    }
}
