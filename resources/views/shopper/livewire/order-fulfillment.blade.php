{{--
    Rendered by App\Livewire\Shopper\OrderFulfillment only for orders whose
    shipments a provider fulfils (App\Shipping\Contracts\FulfillsShipments).
    Shopper's own fulfillment card renders first (with its manual label action
    suppressed via OrderFulfillment::hasUnfulfilledItems()), followed by the
    provider's native-style action bar right underneath.
--}}
<div>
    @include('shopper::livewire.components.orders.fulfillment')

    <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
        <div class="text-sm text-gray-500 dark:text-gray-400">
            @if ($providerAwbs)
                <span>
                    Resi {{ $providerName }}:
                    <span class="font-medium text-gray-900 dark:text-white om-mono">{{ implode(', ', $providerAwbs) }}</span>
                </span>
                <span class="block text-xs text-gray-400 dark:text-gray-500">
                    Resi ini terbit dari penyedia pengiriman, tidak perlu diketik.
                </span>
            @elseif ($allShipmentsCancelled ?? false)
                <span>Semua pengiriman pada pesanan ini sudah dibatalkan.</span>
            @elseif ($hasPickupRequested && ! $orderIsCancelled)
                <span>Penjemputan kurir sudah dijadwalkan. Menunggu nomor resi diterbitkan kurir.</span>
            @elseif ($orderIsPaid)
                <span>{{ ($isCodOrder ?? false) ? 'Pesanan COD siap diproses.' : 'Pembayaran lunas.' }} Terbitkan resi dan stikernya dari {{ $providerName }}.</span>
            @elseif ($orderIsCancelled)
                <span>Pesanan ini sudah dibatalkan, jadi tidak ada resi yang diterbitkan.</span>
            @elseif ($orderIsRefunded)
                <span>Dana pesanan ini sudah dikembalikan. Batalkan pesanan agar pengirimannya ditutup.</span>
            @else
                <span>Menunggu pelunasan. Setelah lunas, resi {{ $providerName }} terbit otomatis.</span>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            @if ($canPrintProviderLabel)
                <x-filament::button
                    tag="a"
                    :href="$printProviderLabelRoute"
                    download
                    icon="heroicon-o-printer"
                    color="primary"
                    size="sm"
                >
                    {{ $printProviderLabelText ?? ($providerAwbs !== [] ? "Cetak Stiker {$providerName}" : 'Cetak Stiker Resi') }}
                </x-filament::button>
            @endif

            @if ($allShipmentsCancelled ?? false)
                {{-- Cancelled shipments cannot issue a new AWB; reship from shipment list if needed. --}}
            @elseif ($orderIsCancelled)
                {{-- A cancelled order gets no new resi. --}}
            @elseif ($hasPickupRequested)
                <x-filament::button
                    wire:click="issueProviderFulfillment"
                    wire:loading.attr="disabled"
                    icon="heroicon-o-arrow-path"
                    color="gray"
                    size="sm"
                >
                    <span wire:loading.remove wire:target="issueProviderFulfillment">Cek / Perbarui Resi Kurir</span>
                    <span wire:loading wire:target="issueProviderFulfillment">Memeriksa…</span>
                </x-filament::button>
            @elseif (($hasUnfulfilledProviderShipment ?? ($providerAwbs === [])) && $orderIsPaid)
                <x-filament::button
                    wire:click="issueProviderFulfillment"
                    wire:loading.attr="disabled"
                    icon="heroicon-o-paper-airplane"
                    color="primary"
                    size="sm"
                >
                    <span wire:loading.remove wire:target="issueProviderFulfillment">Terbitkan Resi {{ $providerName }}</span>
                    <span wire:loading wire:target="issueProviderFulfillment">Menerbitkan…</span>
                </x-filament::button>
            @endif
        </div>
    </div>

    @if (! empty($fulfillmentErrors ?? []))
        <div class="mt-4 space-y-2">
            <x-shopper::alert
                color="danger"
                icon="heroicon-o-exclamation-triangle"
                :title="'Kendala Pengiriman ' . $providerName"
                :message="implode(' | ', $fulfillmentErrors)"
            />
            @if ($orderIsPaid)
                <div class="flex justify-end">
                    <x-filament::button wire:click="issueProviderFulfillment" size="xs" color="danger">
                        Coba Ulang
                    </x-filament::button>
                </div>
            @endif
        </div>
    @endif

    @if (! empty($shipmentCards ?? []))
        <div class="mt-4 divide-y divide-gray-200 border-t border-gray-200 pt-2 dark:divide-white/10 dark:border-white/10">
            @foreach ($shipmentCards as $card)
                <div class="flex items-center justify-between gap-3 py-2 text-xs">
                    <div class="min-w-0 flex-1 text-gray-500 dark:text-gray-400">
                        <span class="font-medium text-gray-900 dark:text-white">{{ $card['carrier_name_display'] ?: $card['carrier'] }} ({{ $card['service'] }})</span>
                        <span> · {{ $card['status_label'] }}</span>
                        @if ($card['delivery_order_no'])
                            <span> · Ref: <code class="om-mono">{{ $card['delivery_order_no'] }}</code></span>
                        @endif
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        @if ($card['can_track'] ?? false)
                            <x-filament::button wire:click="refreshShipmentTracking({{ $card['id'] }})" size="xs" color="gray">
                                Lacak
                            </x-filament::button>
                        @endif
                        @if ($card['can_reship'] ?? false)
                            <x-filament::button wire:click="reshipShipment({{ $card['id'] }})" size="xs" color="primary">
                                Kirim Ulang
                            </x-filament::button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
