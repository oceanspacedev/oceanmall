<div>
    @if ($canOverride)
        <div class="py-4">
            <x-shopper::card
                title="Pindah Gudang Pengirim (Re-alokasi Stok)"
                description="Dapat dipindahkan sebelum paket didaftarkan ke kurir. Setelah pickup diminta atau resi terbit, gudang pengirim otomatis terkunci."
            >
                <div class="space-y-4">
                    @if ($successMessage)
                        <x-shopper::alert
                            color="success"
                            icon="heroicon-o-check-circle"
                            :message="$successMessage"
                        />
                    @endif

                    @if ($overrideError)
                        <x-shopper::alert
                            color="danger"
                            icon="heroicon-o-exclamation-circle"
                            :message="$overrideError"
                        />
                    @endif

                    <form wire:submit="applyOverride" class="space-y-4">
                        {{ $this->overrideForm }}

                        <div class="flex justify-end">
                            <x-filament::button
                                type="submit"
                                size="sm"
                                color="gray"
                                icon="phosphor-arrows-left-right"
                            >
                                Pindahkan Stok Gudang
                            </x-filament::button>
                        </div>
                    </form>

                    @if ($overrideLogs->isNotEmpty())
                        <div class="border-t border-gray-200 pt-4 dark:border-white/10">
                            <p class="text-xs font-semibold text-gray-700 dark:text-gray-300">Riwayat Override Gudang</p>
                            <ul class="mt-2 space-y-1.5 text-xs text-gray-500 dark:text-gray-400">
                                @foreach ($overrideLogs as $log)
                                    <li>
                                        {{ $log->created_at?->translatedFormat('d M Y H:i') }} ·
                                        {{ $log->fromInventory?->name ?? '?' }} &rarr; {{ $log->toInventory?->name ?? '?' }}
                                        (Qty {{ (int) data_get($log->payload, 'move.qty', 0) }})
                                        @if (data_get($log->payload, 'reason'))
                                            · "{{ data_get($log->payload, 'reason') }}"
                                        @endif
                                        @if ($log->actor)
                                            oleh {{ $log->actor->full_name }}
                                        @endif
                                        @foreach ($log->courierChanges() as $courier)
                                            <span class="block">{{ $courier }}</span>
                                        @endforeach
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </x-shopper::card>
        </div>
    @endif
</div>
