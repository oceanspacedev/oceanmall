<div>
    <div class="flex items-center justify-between">
        <h4 class="text-sm leading-5 font-medium text-gray-900 dark:text-white">
            {{ __('shopper::pages/products.quantity_inventory') }}
        </h4>
        @if ($this->bundleItems === [])
            <div class="ml-4 flex items-center">
                {{ $this->stockAction }}
            </div>
        @endif
    </div>

    @if ($this->bundleItems !== [])
        <div class="mt-3 rounded-lg bg-gray-50 px-4 py-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10">
            {{ \App\Livewire\Shopper\Products\BundleStockNote::render($variant, $this->bundleItems) }}
        </div>
    @endif

    <x-filament-actions::modals />

    <div class="mt-5 overflow-hidden rounded-xl bg-white ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
            <thead class="bg-gray-50 dark:bg-white/5">
                <x-shopper::tables.table-head>
                    {{ __('shopper::pages/products.inventory_name') }}
                </x-shopper::tables.table-head>
                <x-shopper::tables.table-head class="text-right">
                    {{ __('shopper::words.available') }}
                </x-shopper::tables.table-head>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-white/10" x-max="1">
                @foreach ($this->inventories as $inventory)
                    <tr>
                        <x-shopper::tables.table-cell class="whitespace-no-wrap">
                            <div class="flex items-center gap-2">
                                {{ $inventory->name }}

                                @if ($inventory->is_default)
                                    <x-filament::badge color="gray">
                                        {{ __('shopper::words.default') }}
                                    </x-filament::badge>
                                @endif
                            </div>
                        </x-shopper::tables.table-cell>
                        <x-shopper::tables.table-cell class="text-right">
                            {{ $variant->stockInventory($inventory->id) }}
                        </x-shopper::tables.table-cell>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="mt-6">
        <h5 class="text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">
            Riwayat Mutasi Stok Varian (Terbaru)
        </h5>
        <div class="mt-2 overflow-x-auto rounded-xl bg-white ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
                <thead class="bg-gray-50 dark:bg-white/5">
                    <tr>
                        <x-shopper::tables.table-head>Waktu</x-shopper::tables.table-head>
                        <x-shopper::tables.table-head>Kejadian</x-shopper::tables.table-head>
                        <x-shopper::tables.table-head>Gudang</x-shopper::tables.table-head>
                        <x-shopper::tables.table-head>Alasan / Catatan</x-shopper::tables.table-head>
                        <x-shopper::tables.table-head>Oleh Staf</x-shopper::tables.table-head>
                        <x-shopper::tables.table-head class="text-right">Pergerakan</x-shopper::tables.table-head>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    @forelse ($this->histories as $history)
                        <tr>
                            <x-shopper::tables.table-cell class="whitespace-nowrap text-gray-500 dark:text-gray-400">
                                {{ $history->created_at?->diffForHumans() }}
                            </x-shopper::tables.table-cell>
                            <x-shopper::tables.table-cell class="text-gray-900 dark:text-gray-100">
                                {{ \App\Livewire\Shopper\Products\StockHistory::event($history) }}
                            </x-shopper::tables.table-cell>
                            <x-shopper::tables.table-cell class="text-gray-900 dark:text-gray-100">
                                {{ $history->inventory?->name ?? '-' }}
                            </x-shopper::tables.table-cell>
                            <x-shopper::tables.table-cell class="text-gray-600 dark:text-gray-300">
                                {{ \App\Livewire\Shopper\Products\StockHistory::note($history) ?? '-' }}
                            </x-shopper::tables.table-cell>
                            <x-shopper::tables.table-cell class="text-gray-600 dark:text-gray-300">
                                {{ \App\Livewire\Shopper\Products\StockHistory::staff($history) ?? '-' }}
                            </x-shopper::tables.table-cell>
                            <x-shopper::tables.table-cell class="text-right">
                                <x-filament::badge size="sm" :color="str_starts_with(\App\Livewire\Shopper\Products\StockHistory::movement($history), '-') ? 'danger' : 'success'">
                                    {{ \App\Livewire\Shopper\Products\StockHistory::movement($history) }}
                                </x-filament::badge>
                            </x-shopper::tables.table-cell>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                                Belum ada riwayat mutasi stok.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
