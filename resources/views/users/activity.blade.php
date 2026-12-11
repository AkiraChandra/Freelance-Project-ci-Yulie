<section class="mb-8 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="employee-activity-title">
    <h2 id="employee-activity-title" class="text-lg font-bold text-slate-900">Aktivitas Karyawan</h2>
    <p class="mt-1 text-sm text-slate-500">Status berdasarkan penggunaan aplikasi, diperbarui otomatis setiap 5 menit.</p>
    <div class="mt-4 overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-slate-200 text-slate-600">
                <tr><th scope="col" class="p-3">Karyawan</th><th scope="col" class="p-3">Aktivitas</th><th scope="col" class="p-3">Login terakhir</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @php($cutoff = now()->subMinutes(5))
                @forelse ($employees as $employee)
                    <tr>
                        <td class="p-3 font-semibold text-slate-900">{{ $employee->name }}</td>
                        <td class="p-3">
                            @if ($employee->last_activity_at && $employee->last_activity_at->gte($cutoff))
                                <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-emerald-800">Sedang aktif</span>
                            @else
                                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-600">Tidak ada aktivitas terbaru</span>
                            @endif
                        </td>
                        <td class="p-3 text-slate-600">
                            @if ($employee->last_login_at)
                                <time datetime="{{ $employee->last_login_at->toIso8601String() }}">{{ $employee->last_login_at->copy()->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</time>
                            @else
                                Belum pernah login
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="p-3 text-slate-600">Belum ada akun karyawan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($employees->hasPages())
        <div class="mt-4">{{ $employees->links() }}</div>
    @endif
</section>
