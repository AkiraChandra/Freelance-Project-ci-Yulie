<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Tests\TestCase;

class InvoicePdfTest extends TestCase
{
    public function test_edited_supplementary_invoice_keeps_its_section_behavior(): void
    {
        $invoice = new Invoice(['nota_number' => 'C0001/IMP/005/S1/A']);
        $this->assertTrue($invoice->isSupplementary());
        $this->assertSame('C0001/IMP/005/S1/B', $invoice->nextEditedNotaNumber());
    }

    public function test_invoice_edit_suffix_advances_independently_of_the_supplementary_number(): void
    {
        foreach ([
            'C0001/IMP/005' => 'C0001/IMP/005/A',
            'C0001/IMP/005/A' => 'C0001/IMP/005/B',
            'C0001/IMP/005/Z' => 'C0001/IMP/005/AA',
            'C0001/IMP/005/S2' => 'C0001/IMP/005/S2/A',
        ] as $current => $next) {
            $this->assertSame($next, (new Invoice(['nota_number' => $current]))->nextEditedNotaNumber());
        }
    }

    public function test_supplementary_pdf_omits_empty_sections_and_renumbers_the_remaining_section(): void
    {
        $invoice = new class extends Invoice {
            public function getOrderAttribute()
            {
                return null;
            }
        };
        $invoice->fill([
            'nota_number' => 'C0001/IMP/005/S1',
            'vessel_date' => '02.12.2026',
            'sections' => [
                ['name' => 'Reimbursement', 'items' => []],
                ['name' => 'Detail Invoice', 'items' => [['label' => 'Barang 1', 'amount' => 100000]]],
            ],
        ]);

        $html = view('invoices.pdf', ['invoice' => $invoice, 'sectionIndices' => null])->render();

        $this->assertStringNotContainsString('Reimbursement', $html);
        $this->assertMatchesRegularExpression('/I\)<\/td>\s*<td[^>]+>Detail Invoice/', $html);
        $this->assertStringContainsString('Barang 1', $html);
    }

    public function test_pdf_includes_order_issue_only_when_printing_notes_is_enabled_on_the_invoice(): void
    {
        $invoice = new class extends Invoice {
            public function getOrderAttribute()
            {
                return (object) ['issue' => 'Container seal damaged'];
            }
        };
        $invoice->fill([
            'vessel_date' => '01.02.2026',
            'sections' => [['name' => 'Freight', 'items' => [['label' => 'Shipping', 'amount' => 100]]]],
        ]);

        $html = '';
        $pdf = app('dompdf.wrapper');
        Pdf::shouldReceive('loadView')->times(3)->andReturnUsing(function ($view, $data) use (&$html, $pdf) {
            $html = view($view, $data)->render();

            return $pdf->loadHTML($html);
        });

        foreach ([
            ['?show_notes=1', false],
            ['', true],
            ['?sections=0&show_notes=0', true],
        ] as [$query, $expected]) {
            $invoice->show_notes = $expected;
            app(InvoiceController::class)->generatePdf(Request::create('/invoices/1/pdf'.$query), $invoice);
            $this->assertSame($expected, str_contains($html, 'Notes: Container seal damaged'));
        }
    }

    public function test_legacy_invoice_sections_render_as_a_pdf(): void
    {
        $invoice = new class extends Invoice {
            public function getOrderAttribute()
            {
                return null;
            }
        };
        $invoice->fill([
            'nota_number' => 'INV/001',
            'vessel_date' => '01.02.2026',
            'sections' => json_encode([
                ['name' => 'Freight', 'items' => [['label' => 'Shipping', 'amount' => 100]]],
            ], JSON_THROW_ON_ERROR),
        ]);

        foreach (['/invoices/1/pdf', '/invoices/1/pdf?sections=0'] as $url) {
            $response = app(InvoiceController::class)->generatePdf(Request::create($url), $invoice);

            $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
            $this->assertSame('inline; filename=Invoice-INV-001.pdf', $response->headers->get('Content-Disposition'));
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
    }
}
