<div class="mb-8 flex flex-col gap-3 sm:flex-row sm:items-center">
    <div class="flex-1">
        <label for="invoice-notes" class="mb-1 block text-sm font-semibold text-gray-800">Notes</label>
        <textarea id="invoice-notes" rows="2" readonly
            placeholder="Tidak ada masalah pada order"
            class="w-full rounded-lg border-gray-300 bg-gray-50 text-sm text-gray-700"
            @unless(isset($invoice)) x-bind:value="selectedOrder?.issue ?? ''" @endunless>{{ $invoice->order->issue ?? '' }}</textarea>
    </div>
    <label class="inline-flex items-center gap-2 text-sm text-gray-800">
        <input type="hidden" name="show_notes" value="0">
        <input type="checkbox" name="show_notes" value="1"
            @checked(old('show_notes', empty($isSusulan) && ($invoice->show_notes ?? false)))>
        Cetak Notes
    </label>
</div>
