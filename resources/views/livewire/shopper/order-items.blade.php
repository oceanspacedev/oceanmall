{{-- Shopper's order-items: the product's name is written out in full, a bundle's contents under it. --}}
<div>
    <div class="flex items-center justify-between gap-2">
        <h3 class="text-lg font-semibold text-gray-900 dark:text-white">
            {{ __('shopper::pages/products.menu') }}
        </h3>
        <div class="flex items-center space-x-3">
            <span class="text-sm font-medium whitespace-nowrap text-gray-500 dark:text-gray-400">
                {{ __('shopper::words.per_page') }}
            </span>
            <x-filament::input.wrapper aria-label="{{ __('shopper::words.per_page_items') }}">
                <x-filament::input.select wire:model.live="perPage">
                    <option value="3">3</option>
                    <option value="5">5</option>
                    <option value="10">10</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
    </div>

    <ul class="mt-2 divide-y divide-gray-100 dark:divide-white/5">
        @foreach ($items as $item)
            @php($listed = isset($contents[$item->id]))
            <li @class(['flex flex-col gap-2 py-3 sm:flex-row sm:justify-between', 'sm:items-start' => $listed, 'sm:items-center' => ! $listed]) wire:key="order-item-{{ $item->id }}">
                <div @class(['flex min-w-0 flex-1 gap-2', 'items-start' => $listed, 'items-center' => ! $listed])>
                    <img
                        class="size-6 shrink-0 rounded object-cover"
                        src="{{ $item->product?->getFirstMediaUrl(config('shopper.media.storage.thumbnail_collection')) ?? shopper_fallback_url() }}"
                        alt="{{ $item->name }}"
                    />
                    <div class="min-w-0">
                        <p class="text-sm break-words text-gray-900 dark:text-white">
                            {{ $item->name }}
                        </p>
                        @if ($listed)
                            <div class="mt-1 flex gap-1 text-xs text-gray-500 dark:text-gray-400">
                                <span class="shrink-0">Isi per paket:</span>
                                <ul class="min-w-0 break-words">
                                    @foreach ($contents[$item->id] as $component)
                                        <li>{{ $component }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                    <span class="shrink-0 text-xs whitespace-nowrap text-gray-500 dark:text-gray-400">
                        &times; {{ $item->quantity }}
                    </span>
                </div>
                <div class="flex shrink-0 items-center justify-between gap-2 pl-8 sm:pl-3">
                    @if ($item->fulfillment_status)
                        <x-filament::badge
                            size="sm"
                            :color="$item->fulfillment_status->getColor()"
                            :icon="$item->fulfillment_status->getIcon()"
                        >
                            {{ $item->fulfillment_status->getLabel() }}
                        </x-filament::badge>
                    @endif
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300">
                        {{ shopper_money_format($item->total, $order->currency_code) }}
                    </span>
                </div>
            </li>
        @endforeach
    </ul>

    @if ($items->hasPages())
        <div class="mt-4">
            {{ $items->links() }}
        </div>
    @endif
</div>
