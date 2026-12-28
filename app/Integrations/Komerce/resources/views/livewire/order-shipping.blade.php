<div>
    <x-shopper::card class="[&>div:first-of-type]:p-0">
        <x-slot:title>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <x-filament::section.heading class="font-heading font-semibold text-gray-950 dark:text-white">
                        Pengiriman RajaOngkir / Komerce
                    </x-filament::section.heading>

                    @if ($allCancelled ?? false)
                        <x-filament::badge color="danger" size="sm">Dibatalkan</x-filament::badge>
                    @elseif (($allHaveAwb ?? false) && ! ($anyRegistered ?? false))
                        <x-filament::badge color="success" size="sm">Resi Manual Terbit</x-filament::badge>
                    @elseif ($komerceEnabled)
                        @if (($allRegistered ?? false) && ! ($needsPickup ?? false) && ($canPrintAnyLabel || ($allHaveAwb ?? false)))
                            <x-filament::badge color="success" size="sm">Terkirim ke Komerce</x-filament::badge>
                        @elseif (($allRegistered ?? false) && ! ($needsPickup ?? false))
                            <x-filament::badge color="info" size="sm">Menunggu Resi Kurir</x-filament::badge>
                        @elseif ($anyRegistered ?? false)
                            <x-filament::badge color="info" size="sm">Sebagian Terdaftar</x-filament::badge>
                        @else
                            <x-filament::badge color="warning" size="sm">Belum Terdaftar</x-filament::badge>
                        @endif
                    @elseif ($anyRegistered ?? false)
                        @if (($allHaveAwb ?? false) || (($allRegistered ?? false) && ! ($needsPickup ?? false)))
                            <x-filament::badge color="success" size="sm">Terkirim ke Komerce</x-filament::badge>
                        @else
                            <x-filament::badge color="info" size="sm">Sebagian Terdaftar</x-filament::badge>
                        @endif
                    @elseif ($allHaveAwb ?? false)
                        <x-filament::badge color="success" size="sm">Resi Manual Terbit</x-filament::badge>
                    @elseif ($anyHasAwb ?? false)
                        <x-filament::badge color="info" size="sm">Sebagian Resi Manual</x-filament::badge>
                    @elseif ($shippingCostEnabled ?? false)
                        <x-filament::badge color="warning" size="sm">Menunggu Resi Manual</x-filament::badge>
                    @else
                        <x-filament::badge color="gray" size="sm">Menunggu Resi Manual</x-filament::badge>
                    @endif

                    @if ($order->paymentMethod)
                        <x-filament::badge color="gray" size="sm">
                            {{ $order->paymentMethod->title }}
                        </x-filament::badge>
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    @if ($canSyncPayment)
                        <x-filament::button
                            type="button"
                            wire:click="markPaidAndProcessDelivery"
                            wire:loading.attr="disabled"
                            color="primary"
                            size="xs"
                        >
                            <span wire:loading.remove wire:target="markPaidAndProcessDelivery">{{ $komerceEnabled && ! $orderIsCancelled ? 'Cek pembayaran & jadwalkan jemput' : 'Cek pembayaran' }}</span>
                            <span wire:loading wire:target="markPaidAndProcessDelivery">Memeriksa…</span>
                        </x-filament::button>
                    @endif

                    @if ($komerceEnabled && ($orderIsPaid ?? false) && $hasUnprocessedShipment)
                        <x-filament::button
                            type="button"
                            wire:click="processAllDeliveryOrders"
                            wire:loading.attr="disabled"
                            color="primary"
                            size="xs"
                        >
                            <span wire:loading.remove wire:target="processAllDeliveryOrders">
                                {{ ($needsPickup ?? false) ? 'Jadwalkan jemput' : 'Daftarkan & jadwalkan jemput' }}
                            </span>
                            <span wire:loading wire:target="processAllDeliveryOrders">Memproses…</span>
                        </x-filament::button>
                    @endif

                    @if ($hasTrackableShipment && ($canTrackShipping ?? false))
                        <x-filament::button
                            type="button"
                            wire:click="refreshTracking"
                            wire:loading.attr="disabled"
                            color="gray"
                            size="xs"
                        >
                            <span wire:loading.remove wire:target="refreshTracking">Lacak Status Kurir</span>
                            <span wire:loading wire:target="refreshTracking">Memperbarui…</span>
                        </x-filament::button>
                    @endif

                    @if ($canPrintAnyLabel)
                        <x-filament::button
                            tag="a"
                            :href="route('shopper.orders.fulfillment.print-label', ['order' => $order, 'download' => 1])"
                            download
                            icon="heroicon-o-printer"
                            color="gray"
                            size="xs"
                        >
                            Cetak Semua Stiker Resi
                        </x-filament::button>
                    @endif
                </div>
            </div>
        </x-slot:title>

        @if ($successMessage || $overrideError)
            <div class="space-y-3 p-4 border-b border-gray-200 dark:border-white/10">
                @if ($successMessage)
                    <x-shopper::alert color="success" icon="heroicon-o-check-circle" :message="$successMessage" />
                @endif

                @if ($overrideError)
                    <x-shopper::alert color="danger" icon="heroicon-o-exclamation-circle" :message="$overrideError" />
                @endif
            </div>
        @endif

        @if (count($shipments) > 0)
            <div class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($shipments as $shipment)
                    @php
                        $status = $shipment['status'] ?? 'pending';
                        $statusColor = match ($status) {
                            'delivered' => 'success',
                            'picked_up', 'in_transit', 'shipped' => 'info',
                            'labeled' => 'primary',
                            'cancelled' => 'danger',
                            default => 'warning',
                        };
                        $awbNumber = $shipment['awb'] ?: $shipment['tracking_number'];
                        $awbLabel = $awbNumber ?: (($shipment['needs_pickup'] ?? false) ? 'Menunggu jemput kurir' : 'Belum terbit');
                    @endphp

                    <dl class="divide-y divide-gray-100 dark:divide-white/5">
                        <div class="space-y-1 p-4 sm:grid sm:grid-cols-3 sm:items-center sm:gap-4 sm:space-y-0">
                            <dt class="text-sm leading-5 font-medium text-gray-500 dark:text-gray-400">
                                Ekspedisi
                            </dt>
                            <dd class="flex flex-wrap items-center justify-between gap-2 text-sm leading-5 text-gray-900 sm:col-span-2 dark:text-white">
                                <div class="flex flex-wrap items-center gap-2">
                                    @if (! empty($shipment['carrier_logo']))
                                        <img
                                            src="{{ $shipment['carrier_logo'] }}"
                                            alt="{{ $shipment['carrier_name_display'] ?? $shipment['carrier'] }}"
                                            class="h-5 w-auto shrink-0 rounded object-contain"
                                            onerror="this.onerror=null; this.src='{{ \App\Support\CarrierLogos::local(strtolower((string) ($shipment['carrier_code'] ?? ''))) ?? asset('images/couriers/manual.svg') }}';"
                                        />
                                    @endif
                                    <span class="font-medium">{{ $shipment['carrier_name_display'] ?? $shipment['carrier'] }}</span>
                                    @if (! empty($shipment['service']))
                                        <x-filament::badge color="gray" size="sm">{{ $shipment['service'] }}</x-filament::badge>
                                    @endif
                                    <x-filament::badge :color="$statusColor" size="sm">{{ $shipment['status_label'] }}</x-filament::badge>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($shipment['can_print_label'])
                                        <x-filament::button
                                            tag="a"
                                            :href="route('shopper.orders.fulfillment.print-label', ['order' => $order, 'shipment' => $shipment['id'], 'download' => 1])"
                                            download
                                            icon="heroicon-o-printer"
                                            color="gray"
                                            size="xs"
                                        >
                                            Cetak Stiker Resi
                                        </x-filament::button>
                                    @endif

                                    @if ($status !== 'cancelled' && $awbNumber && ($canTrackShipping ?? false))
                                        <x-filament::button
                                            type="button"
                                            wire:click="refreshTracking({{ $shipment['id'] }})"
                                            wire:loading.attr="disabled"
                                            size="xs"
                                            color="gray"
                                        >
                                            <span wire:loading.remove wire:target="refreshTracking({{ $shipment['id'] }})">Lacak Paket</span>
                                            <span wire:loading wire:target="refreshTracking({{ $shipment['id'] }})">Melacak…</span>
                                        </x-filament::button>
                                    @endif

                                    @if ($shipment['can_reship'] ?? false)
                                        <x-filament::button
                                            type="button"
                                            wire:click="reshipShipment({{ $shipment['id'] }})"
                                            wire:loading.attr="disabled"
                                            size="xs"
                                            color="primary"
                                        >
                                            Kirim Ulang
                                        </x-filament::button>
                                    @endif

                                    @if ($status !== 'cancelled' && ! ($shipment['is_superseded'] ?? false) && $komerceEnabled && ($orderIsPaid ?? false) && ($shipment['needs_pickup'] ?? false))
                                        <x-filament::button
                                            type="button"
                                            wire:click="requestPickup({{ $shipment['id'] }})"
                                            wire:loading.attr="disabled"
                                            size="xs"
                                            color="primary"
                                        >
                                            Jadwalkan jemput
                                        </x-filament::button>
                                    @elseif ($status !== 'cancelled' && ! ($shipment['is_superseded'] ?? false) && $komerceEnabled && ($shipment['driver'] ?? null) !== 'manual' && ($orderIsPaid ?? false) && ! $shipment['can_print_label'] && ! $awbNumber)
                                        <x-filament::button
                                            type="button"
                                            wire:click="processDeliveryOrder({{ $shipment['id'] }})"
                                            wire:loading.attr="disabled"
                                            size="xs"
                                            color="primary"
                                        >
                                            Daftarkan & jadwalkan jemput
                                        </x-filament::button>
                                    @endif
                                </div>
                            </dd>
                        </div>

                        <div class="space-y-1 p-4 sm:grid sm:grid-cols-3 sm:gap-4 sm:space-y-0">
                            <dt class="text-sm leading-5 font-medium text-gray-500 dark:text-gray-400">
                                Nomor Resi (AWB)
                            </dt>
                            <dd class="flex flex-wrap items-center gap-2 text-sm leading-5 text-gray-900 sm:col-span-2 dark:text-white" x-data="{ copied: false }">
                                <span class="om-mono font-medium break-all">{{ $awbLabel }}</span>
                                @if ($awbNumber)
                                    <button
                                        type="button"
                                        class="text-xs font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400"
                                        @click="navigator.clipboard.writeText('{{ $awbNumber }}'); copied = true; setTimeout(() => copied = false, 2000)"
                                    >
                                        <span x-show="! copied">Salin</span>
                                        <span x-show="copied" x-cloak class="text-success-600 dark:text-success-400">Tersalin</span>
                                    </button>
                                @endif
                            </dd>
                        </div>

                        @if (($komerceEnabled && ($shipment['driver'] ?? null) !== 'manual') || filled($shipment['delivery_order_no']))
                            <div class="space-y-1 p-4 sm:grid sm:grid-cols-3 sm:gap-4 sm:space-y-0">
                                <dt class="text-sm leading-5 font-medium text-gray-500 dark:text-gray-400">
                                    ID Order Komerce
                                </dt>
                                <dd class="flex flex-wrap items-center gap-2 text-sm leading-5 text-gray-900 sm:col-span-2 dark:text-white">
                                    <span class="om-mono break-all">{{ $shipment['delivery_order_no'] ?? 'Belum terdaftar' }}</span>
                                    @if ($shipment['delivery_order_no'])
                                        <x-filament::badge color="success" size="sm">Terdaftar</x-filament::badge>
                                    @endif
                                </dd>
                            </div>
                        @else
                            <div class="space-y-1 p-4 sm:grid sm:grid-cols-3 sm:gap-4 sm:space-y-0">
                                <dt class="text-sm leading-5 font-medium text-gray-500 dark:text-gray-400">
                                    Cara kirim
                                </dt>
                                <dd class="flex flex-wrap items-center gap-2 text-sm leading-5 text-gray-900 sm:col-span-2 dark:text-white">
                                    <span>{{ ($shippingCostEnabled ?? false) ? 'Resi diketik staf' : 'Pengiriman manual' }}</span>
                                    @if ($awbNumber)
                                        <x-filament::badge color="success" size="sm">Resi Manual</x-filament::badge>
                                    @else
                                        <x-filament::badge color="gray" size="sm">Ketik lewat Buat Label Pengiriman</x-filament::badge>
                                    @endif
                                </dd>
                            </div>
                        @endif

                        <div class="space-y-1 p-4 sm:grid sm:grid-cols-3 sm:gap-4 sm:space-y-0">
                            <dt class="text-sm leading-5 font-medium text-gray-500 dark:text-gray-400">
                                Biaya Ongkir
                            </dt>
                            <dd class="text-sm leading-5 text-gray-900 sm:col-span-2 dark:text-white om-tabular">
                                {{ shopper_money_format((int) $shipment['cost'], $shipment['currency'] ?? $order->currency_code) }}
                            </dd>
                        </div>

                        <div class="space-y-1 p-4 sm:grid sm:grid-cols-3 sm:gap-4 sm:space-y-0">
                            <dt class="text-sm leading-5 font-medium text-gray-500 dark:text-gray-400">
                                Gudang &amp; Tujuan
                            </dt>
                            <dd class="space-y-2 text-sm leading-5 text-gray-900 sm:col-span-2 dark:text-white">
                                <div>
                                    <span class="font-medium">{{ $shipment['shipper_name'] }}</span>
                                    @if ($shipment['shipper_address'])
                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $shipment['shipper_address'] }}</p>
                                    @endif
                                </div>
                                <div>
                                    <span class="font-medium">
                                        {{ $shipment['receiver_name'] }}
                                        @if (! empty($shipment['receiver_phone']) && $shipment['receiver_phone'] !== '-')
                                            <span class="font-normal text-gray-500 dark:text-gray-400">· {{ $shipment['receiver_phone'] }}</span>
                                        @endif
                                    </span>
                                    @if ($shipment['receiver_address'] && $shipment['receiver_address'] !== '-')
                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $shipment['receiver_address'] }}</p>
                                    @endif
                                </div>
                            </dd>
                        </div>

                        <div class="space-y-1 p-4 sm:grid sm:grid-cols-3 sm:gap-4 sm:space-y-0">
                            <dt class="text-sm leading-5 font-medium text-gray-500 dark:text-gray-400">
                                Item dalam Paket ({{ count($shipment['lines']) }})
                            </dt>
                            <dd class="text-sm leading-5 text-gray-900 sm:col-span-2 dark:text-white">
                                <ul class="space-y-1">
                                    @foreach ($shipment['lines'] as $line)
                                        <li>
                                            <span>{{ $line['name'] }}</span>
                                            <span class="whitespace-nowrap text-gray-500 dark:text-gray-400">&times; {{ $line['qty'] }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </dd>
                        </div>

                        @if (! empty($shipment['fulfillment_error']) && $komerceEnabled && $status !== 'cancelled' && empty($awbNumber))
                            <div class="p-4">
                                <x-shopper::alert
                                    color="danger"
                                    icon="heroicon-o-exclamation-triangle"
                                    title="Kendala Pengiriman"
                                    :message="$shipment['fulfillment_error']"
                                />
                            </div>
                        @endif

                        @if (($canSimulateCourier ?? false) && ($orderIsPaid ?? false) && $status !== 'cancelled' && ! ($shipment['is_superseded'] ?? false))
                            <div class="space-y-2 p-4 sm:grid sm:grid-cols-3 sm:items-center sm:gap-4 sm:space-y-0">
                                <dt class="text-sm leading-5 font-medium text-gray-500 dark:text-gray-400">
                                    Simulasi kurir (hanya saat uji coba)
                                </dt>
                                <dd class="flex flex-wrap items-center gap-2 sm:col-span-2">
                                    @if (! $awbNumber)
                                        <x-filament::button
                                            type="button"
                                            wire:click="simulateGenerateAwb({{ $shipment['id'] }})"
                                            wire:loading.attr="disabled"
                                            color="gray"
                                            size="xs"
                                        >
                                            Terbitkan Resi Simulasi
                                        </x-filament::button>
                                    @else
                                        @if (in_array($shipment['status'], ['labeled', 'pending', 'ready'], true))
                                            <x-filament::button
                                                type="button"
                                                wire:click="simulateScanPickup({{ $shipment['id'] }})"
                                                wire:loading.attr="disabled"
                                                color="gray"
                                                size="xs"
                                            >
                                                1. Kurir menjemput paket
                                            </x-filament::button>
                                        @endif

                                        @if (in_array($shipment['status'], ['picked_up', 'in_transit', 'shipped'], true))
                                            <x-filament::button
                                                type="button"
                                                wire:click="simulateScanDelivered({{ $shipment['id'] }})"
                                                wire:loading.attr="disabled"
                                                color="gray"
                                                size="xs"
                                            >
                                                2. Paket diterima
                                            </x-filament::button>
                                        @endif

                                        @if ($shipment['status'] === 'delivered')
                                            <x-filament::badge color="success" size="sm">
                                                Paket sudah diterima
                                            </x-filament::badge>
                                        @endif
                                    @endif
                                </dd>
                            </div>
                        @endif
                    </dl>
                @endforeach
            </div>
        @else
            <x-shopper::empty-card
                icon="untitledui-package"
                heading="Belum ada data pengiriman"
                description="Data pengiriman dan resi kurir akan tampil di sini setelah paket dibuat."
            />
        @endif

        @if (count($shipments) > 0 && count($overridableShipments) === 0 && ! $allCancelled && ! $orderIsCancelled)
            <div class="border-t border-gray-200 p-4 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
                Gudang pengirim terkunci karena paket telah terdaftar atau nomor resi telah diterbitkan.
            </div>
        @endif
    </x-shopper::card>
</div>
