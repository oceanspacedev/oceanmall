{{-- Shopper's cell with the date order of the other pages. --}}
@php
    $discount = $getRecord()
@endphp

<p class="text-sm leading-6 text-gray-500 dark:text-gray-400">
    @if ($discount->end_at)
        <span>{{ $discount->start_at->translatedFormat('j M Y') }}</span>
        <span>-</span>
        <span>{{ $discount->end_at->translatedFormat('j M Y') }}</span>
    @else
        <span>
            {{ __('shopper::words.from_date', ['date' => $discount->start_at->translatedFormat('j M Y')]) }}
        </span>
    @endif
</p>
