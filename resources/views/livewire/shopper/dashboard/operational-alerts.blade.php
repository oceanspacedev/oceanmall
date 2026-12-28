<div class="space-y-4">
    @if ($warehousesWithoutPin->isNotEmpty())
        <div class="space-y-2">
            <x-shopper::alert
                color="danger"
                icon="heroicon-o-map-pin"
                title="Ongkir tidak bisa dihitung: gudang belum punya titik koordinat"
                :message="'Penyedia pengiriman yang aktif menghitung ongkir dan menjemput paket memakai latitude dan longitude gudang. Pembeli tidak mendapat pilihan kurir untuk pesanan yang dikirim dari: '.$warehousesWithoutPin->pluck('name')->implode(', ').'. Isi koordinatnya di Pengaturan › Lokasi.'"
            />

            @if (shopper()->auth()->user()?->can('edit_inventories'))
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                    @foreach ($warehousesWithoutPin as $warehouse)
                        <x-shopper::link
                            :href="route('shopper.settings.locations.edit', $warehouse)"
                            wire:navigate
                            class="inline-flex items-center gap-1 font-medium text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                        >
                            Isi koordinat {{ $warehouse->name }}
                            <x-untitledui-arrow-narrow-right class="size-3.5" />
                        </x-shopper::link>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if ($transfersWithoutAccount->isNotEmpty())
        <div class="space-y-2">
            <x-shopper::alert
                color="danger"
                icon="heroicon-o-building-library"
                title="Pembeli tidak tahu harus transfer ke mana"
                :message="'Metode pembayaran '.$transfersWithoutAccount->implode(', ').' aktif tanpa nomor rekening. Isi bank, nomor rekening, dan nama pemiliknya di kolom instruksi metode itu, atau matikan metodenya.'"
            />

            <x-shopper::link
                :href="route('shopper.settings.payment-methods')"
                wire:navigate
                class="inline-flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
            >
                Buka metode pembayaran
                <x-untitledui-arrow-narrow-right class="size-3.5" />
            </x-shopper::link>
        </div>
    @endif

    @if ($ordersToRefund->isNotEmpty() || $returnsToRefund > 0)
        <div class="space-y-2">
            <x-shopper::alert
                color="warning"
                icon="heroicon-o-banknotes"
                title="Dana pelanggan belum dikembalikan"
                :message="collect([
                    $ordersToRefund->isNotEmpty() ? $ordersToRefund->count().' pesanan dibatalkan setelah dibayar.' : null,
                    $returnsToRefund > 0 ? $returnsToRefund.' retur sudah diterima tanpa catatan refund.' : null,
                ])->filter()->implode(' ').' Transfer dananya, lalu catat refundnya.'"
            />

            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                @foreach ($ordersToRefund->take(8) as $order)
                    <x-shopper::link
                        :href="route('shopper.orders.detail', $order)"
                        wire:navigate
                        class="inline-flex items-center gap-1 font-medium text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                    >
                        #{{ $order->number }}
                        <x-untitledui-arrow-narrow-right class="size-3.5" />
                    </x-shopper::link>
                @endforeach

                @if ($returnsToRefund > 0)
                    <x-shopper::link
                        :href="route('shopper.orders.returns')"
                        wire:navigate
                        class="inline-flex items-center gap-1 font-medium text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                    >
                        Daftar retur
                        <x-untitledui-arrow-narrow-right class="size-3.5" />
                    </x-shopper::link>
                @endif
            </div>
        </div>
    @endif

    <div class="om-stat-grid-4">
        <x-shopper::card>
            <x-slot:title>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Bukti Transfer</span>
                    <x-filament::badge size="sm" :color="$pendingProofs > 0 ? 'warning' : 'gray'">
                        {{ $pendingProofs > 0 ? 'Perlu Cek' : 'Aman' }}
                    </x-filament::badge>
                </div>
            </x-slot:title>

            <p class="font-heading text-2xl font-bold text-gray-900 dark:text-white om-tabular">
                {{ $pendingProofs }}
            </p>

            <div class="mt-2 flex items-center justify-between">
                <span class="text-xs text-gray-500 dark:text-gray-400">Menunggu verifikasi</span>
                <x-shopper::link
                    :href="route('shopper.orders.payment-proofs')"
                    wire:navigate
                    class="inline-flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                >
                    Lihat
                    <x-untitledui-arrow-narrow-right class="size-3.5" />
                </x-shopper::link>
            </div>
        </x-shopper::card>

        <x-shopper::card>
            <x-slot:title>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Sengketa Dana</span>
                    <x-filament::badge size="sm" :color="$openDisputes > 0 ? 'danger' : 'gray'">
                        {{ $openDisputes > 0 ? 'Terbuka' : 'Bersih' }}
                    </x-filament::badge>
                </div>
            </x-slot:title>

            <p class="font-heading text-2xl font-bold text-gray-900 dark:text-white om-tabular">
                {{ $openDisputes }}
            </p>

            <div class="mt-2 flex items-center justify-between">
                <span class="text-xs text-gray-500 dark:text-gray-400">Sengketa yang belum selesai</span>
                <x-shopper::link
                    :href="route('shopper.orders.disputes')"
                    wire:navigate
                    class="inline-flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                >
                    Tinjau
                    <x-untitledui-arrow-narrow-right class="size-3.5" />
                </x-shopper::link>
            </div>
        </x-shopper::card>

        <x-shopper::card>
            <x-slot:title>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Retur / RMA</span>
                    <x-filament::badge size="sm" :color="$pendingReturns > 0 ? 'warning' : 'gray'">
                        {{ $pendingReturns > 0 ? 'Baru' : 'Normal' }}
                    </x-filament::badge>
                </div>
            </x-slot:title>

            <p class="font-heading text-2xl font-bold text-gray-900 dark:text-white om-tabular">
                {{ $pendingReturns }}
            </p>

            <div class="mt-2 flex items-center justify-between">
                <span class="text-xs text-gray-500 dark:text-gray-400">Permintaan retur baru</span>
                <x-shopper::link
                    :href="route('shopper.orders.returns')"
                    wire:navigate
                    class="inline-flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                >
                    Proses
                    <x-untitledui-arrow-narrow-right class="size-3.5" />
                </x-shopper::link>
            </div>
        </x-shopper::card>

        <x-shopper::card>
            <x-slot:title>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Lunas &gt; 24 Jam</span>
                    <x-filament::badge size="sm" :color="$overdueShipments > 0 ? 'danger' : 'success'">
                        {{ $overdueShipments > 0 ? 'Terlambat' : 'Tepat Waktu' }}
                    </x-filament::badge>
                </div>
            </x-slot:title>

            <p class="font-heading text-2xl font-bold text-gray-900 dark:text-white om-tabular">
                {{ $overdueShipments }}
            </p>

            <div class="mt-2 flex items-center justify-between">
                <span class="text-xs text-gray-500 dark:text-gray-400">Order belum dikirim</span>
                <x-shopper::link
                    :href="route('shopper.orders.index')"
                    wire:navigate
                    class="inline-flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
                >
                    Cek
                    <x-untitledui-arrow-narrow-right class="size-3.5" />
                </x-shopper::link>
            </div>
        </x-shopper::card>
    </div>

    @if ($providerQuotas !== [])
        <x-shopper::card>
            <div class="flex flex-wrap items-center gap-2.5 text-xs">
                <span class="font-semibold text-gray-700 dark:text-gray-200">Status Integrasi Eksternal:</span>
                @foreach ($providerQuotas as $quota)
                    <x-filament::badge size="sm" :color="$quota['exhausted'] ? 'danger' : 'success'">
                        {{ $quota['label'] }}:
                        @if ($quota['limit'] !== null)
                            {{ $quota['used'] }}/{{ $quota['limit'] }}
                        @else
                            {{ $quota['exhausted'] ? 'Terbatas' : 'Normal' }}
                        @endif
                    </x-filament::badge>
                @endforeach
            </div>
        </x-shopper::card>
    @endif
</div>
