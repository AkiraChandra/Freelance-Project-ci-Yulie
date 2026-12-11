<?php

namespace App\Http\Controllers;

use App\Models\ExportOrder;
use App\Models\ImportOrder;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\OperationalStaff;
use App\Models\OperationalStaffAssignment;
use App\Models\Vendor;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        $metrics = $this->metrics();

        if (auth()->user()->hasRole('owner')) {
            $metrics['employeeActivity'] = $this->employees();
        }

        if (! auth()->user()->hasRole('staff')) {
            return view('dashboard', $metrics);
        }

        $recentOrders = $this->recentOrders();
        $upcomingDeadlines = $this->upcomingDeadlines();

        return view('dashboard', $metrics + compact('recentOrders', 'upcomingDeadlines'));
    }

    public function activity(): \Illuminate\Http\Response
    {
        return response()->view('users.activity', ['employees' => $this->employees()])
            ->header('Cache-Control', 'private, no-store');
    }

    private function employees(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return User::whereHas('roles', fn ($query) => $query->whereIn('name', ['staff', 'staff-accounting']))
            ->where('status', '!=', 'rejected')
            ->orderByDesc('last_activity_at')->orderBy('name')->orderBy('id')
            ->paginate(15, ['id', 'name', 'last_login_at', 'last_activity_at'], 'activity_page')
            ->withPath(route('dashboard'));
    }

    private function metrics(): array
    {
        $counts = DB::query()
            ->selectSub(ImportOrder::selectRaw('count(*)'), 'importTotal')
            ->selectSub(ExportOrder::selectRaw('count(*)'), 'exportTotal')
            ->selectSub(ImportOrder::where('status', 'on going')->selectRaw('count(*)'), 'importOngoing')
            ->selectSub(ImportOrder::where('status', 'done')->selectRaw('count(*)'), 'importDone')
            ->selectSub(ExportOrder::where('status', 'on going')->selectRaw('count(*)'), 'exportOngoing')
            ->selectSub(ExportOrder::where('status', 'done')->selectRaw('count(*)'), 'exportDone')
            ->selectSub(Customer::selectRaw('count(*)'), 'totalCustomers')
            ->selectSub(Vendor::selectRaw('count(*)'), 'totalVendors')
            ->selectSub(Invoice::selectRaw('count(*)'), 'totalInvoices')
            ->selectSub(OperationalStaff::where('status', 'active')->selectRaw('count(*)'), 'activeStaff')
            ->selectSub(OperationalStaffAssignment::where('status', 1)->selectRaw('count(*)'), 'pendingAssignments')
            ->selectSub(OperationalStaffAssignment::where('status', 2)->selectRaw('count(*)'), 'acceptedAssignments')
            ->first();

        $metrics = (array) $counts;
        $metrics['totalOrders'] = $counts->importTotal + $counts->exportTotal;

        return $metrics;
    }

    private function recentOrders(): Collection
    {
        $imports = ImportOrder::with('customer')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(fn (ImportOrder $order) => [
                'number' => $order->import_order_number,
                'customer' => $order->customer?->customer_name ?? 'Tanpa customer',
                'type' => 'Impor',
                'status' => $order->status,
                'edit_url' => route('import-orders.edit', $order),
                'created_at' => $order->created_at,
            ]);

        $exports = ExportOrder::with('customer')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(fn (ExportOrder $order) => [
                'number' => $order->export_order_number,
                'customer' => $order->customer?->customer_name ?? 'Tanpa customer',
                'type' => 'Ekspor',
                'status' => $order->status,
                'edit_url' => route('export-orders.edit', $order),
                'created_at' => $order->created_at,
            ]);

        return $imports->concat($exports)
            ->sortByDesc(fn (array $order) => $order['created_at'])
            ->take(3)
            ->values()
            ->map(fn (array $order) => collect($order)->except('created_at')->all());
    }

    private function upcomingDeadlines(): Collection
    {
        $today = Carbon::today();
        $lastDay = $today->copy()->addDays(7);

        $imports = ImportOrder::with('customer')
            ->where('status', 'on going')
            ->whereNotNull('detention_deadline')
            ->whereDate('detention_deadline', '>=', $today)
            ->whereDate('detention_deadline', '<=', $lastDay)
            ->orderBy('detention_deadline')
            ->orderBy('id')
            ->limit(3)
            ->get()
            ->map(fn (ImportOrder $order) => [
                'number' => $order->import_order_number,
                'label' => 'Batas Detention',
                'date' => $order->detention_deadline,
                'edit_url' => route('import-orders.edit', $order),
            ]);

        $exports = ExportOrder::with('customer')
            ->where('status', 'on going')
            ->whereNotNull('closing_date')
            ->whereDate('closing_date', '>=', $today)
            ->whereDate('closing_date', '<=', $lastDay)
            ->orderBy('closing_date')
            ->orderBy('id')
            ->limit(3)
            ->get()
            ->map(fn (ExportOrder $order) => [
                'number' => $order->export_order_number,
                'label' => 'Closing Ekspor',
                'date' => $order->closing_date,
                'edit_url' => route('export-orders.edit', $order),
            ]);

        return $imports->concat($exports)
            ->sortBy(fn (array $deadline) => $deadline['date']->format('Y-m-d'))
            ->take(3)
            ->values();
    }
}
