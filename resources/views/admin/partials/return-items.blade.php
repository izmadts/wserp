{{-- Products on a purchase/sales return row: "Name × qty unit", one per line. --}}
@forelse($items as $item)
    <div class="whitespace-nowrap">
        {{ $item->product->name ?? 'Deleted product' }}
        <span class="text-gray-500">× {{ rtrim(rtrim(number_format((float) $item->quantity, 2, '.', ''), '0'), '.') }}{{ $item->product?->unit ? ' ' . $item->product->unit : '' }}</span>
    </div>
@empty
    <span class="text-gray-400">-</span>
@endforelse
