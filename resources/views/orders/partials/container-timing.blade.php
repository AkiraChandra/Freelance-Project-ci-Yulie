@php
    $timing = \App\Models\OrderContainer::timingSummary(
        $order->containers,
        $order->detention_deadline ?? $order->demurrage_date,
    );
@endphp
@if ($timing['containers'])
    <p class="font-semibold {{ $timing['late'] ? 'text-red-700' : 'text-slate-600' }}">
        {{ $timing['late'] }} kontainer telat
    </p>
    <ul class="text-xs">
        @foreach ($timing['containers'] as $container)
            <li class="{{ $container['late'] ? 'text-red-700' : 'text-slate-600' }}">
                {{ $container['number'] }}: {{ $container['days'] === null ? 'Durasi belum tersedia' : $container['days'].' hari' }}
            </li>
        @endforeach
    </ul>
@else
    <span class="text-slate-400">—</span>
@endif
