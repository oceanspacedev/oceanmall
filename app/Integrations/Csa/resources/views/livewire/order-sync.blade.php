<div>
    <x-shopper::card>
        <x-slot:title>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between py-1">
                <div class="flex items-center gap-3 flex-wrap">
                    <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-primary-600 ring-1 ring-primary-200 dark:bg-primary-500/15 dark:text-primary-400 dark:ring-primary-500/30">
                        <x-heroicon-o-building-office-2 class="size-5" />
                    </div>
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-base font-bold text-gray-900 dark:text-white">
                                Sinkronisasi CSA
                            </span>
                            @if ($record?->status === 'synced')
                                <x-filament::badge color="success" size="sm">Tersinkron</x-filament::badge>
                            @elseif ($record?->status === 'cancelled')
                                <x-filament::badge color="gray" size="sm">Dibatalkan di CSA</x-filament::badge>
                            @elseif ($record?->status === 'failed' || $record?->status === 'cancel_failed')
                                <x-filament::badge color="danger" size="sm">Gagal Sinkron</x-filament::badge>
                            @elseif ($record?->status === 'processing' || $record?->status === 'pending' || $record?->status === 'cancel_pending')
                                <x-filament::badge color="info" size="sm">Dalam Antrean</x-filament::badge>
                            @elseif (! $configured)
                                <x-filament::badge color="gray" size="sm">Belum Dikonfigurasi</x-filament::badge>
                            @else
                                <x-filament::badge color="warning" size="sm">Belum Dikirim</x-filament::badge>
                            @endif
                            <x-filament::badge color="gray" size="sm">{{ $apiType }}</x-filament::badge>
                        </div>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                            Integrasi otomatis transaksi penjualan & pembatalan ke sistem CSA.
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    @if ($canPush)
                        <x-filament::button
                            type="button"
                            wire:click="syncNow"
                            wire:loading.attr="disabled"
                            color="primary"
                            icon="heroicon-o-arrow-up-tray"
                            size="sm"
                        >
                            <span wire:loading.remove wire:target="syncNow">
                                {{ $record ? 'Coba Kirim Lagi' : 'Kirim ke CSA' }}
                            </span>
                            <span wire:loading wire:target="syncNow">Mengirim…</span>
                        </x-filament::button>
                    @endif

                    @if ($canCancel)
                        <x-filament::button
                            type="button"
                            wire:click="cancelInCsa"
                            wire:confirm="Batalkan dokumen {{ $record->csa_document_number }} di CSA?"
                            wire:loading.attr="disabled"
                            color="danger"
                            outlined
                            icon="heroicon-o-x-circle"
                            size="sm"
                        >
                            <span wire:loading.remove wire:target="cancelInCsa">Batalkan di CSA</span>
                            <span wire:loading wire:target="cancelInCsa">Membatalkan…</span>
                        </x-filament::button>
                    @endif

                    <x-filament::button
                        type="button"
                        wire:click="togglePayload"
                        color="gray"
                        size="sm"
                    >
                        {{ $showPayload ? 'Tutup Payload' : 'Lihat Payload' }}
                    </x-filament::button>
                </div>
            </div>
        </x-slot:title>

        <div class="space-y-4">
            @if ($successMessage)
                <div class="rounded-lg border border-success-200 bg-success-50 px-3.5 py-2.5 text-sm text-success-800 dark:border-success-500/30 dark:bg-success-500/10 dark:text-success-300">
                    {{ $successMessage }}
                </div>
            @endif

            @if ($errorMessage || $record?->last_error)
                <div class="rounded-lg border border-danger-200 bg-danger-50 px-3.5 py-2.5 text-sm text-danger-800 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
                    <span class="font-semibold">Error CSA:</span>
                    {{ $errorMessage ?: $record?->last_error }}
                </div>
            @endif

            @if ($record)
                <dl class="om-stat-grid-4 text-sm">
                    <div>
                        <dt class="text-xs text-gray-500 dark:text-gray-400">Nomor Dokumen CSA</dt>
                        <dd class="mt-0.5 font-mono font-semibold text-gray-900 dark:text-white">
                            {{ $record->csa_document_number ?: '-' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-gray-500 dark:text-gray-400">Referensi POS</dt>
                        <dd class="mt-0.5 font-mono text-gray-900 dark:text-white">
                            {{ $record->pos_reference }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-gray-500 dark:text-gray-400">Site / Gudang CSA</dt>
                        <dd class="mt-0.5 text-gray-900 dark:text-white">
                            {{ trim(implode(' · ', array_filter([$record->csa_site_id, $record->csa_warehouse_id]))) ?: '-' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-gray-500 dark:text-gray-400">Customer CSA</dt>
                        <dd class="mt-0.5 text-gray-900 dark:text-white">
                            {{ $record->csa_customer_id ? $record->csa_customer_id.($record->csa_customer_name ? " ({$record->csa_customer_name})" : '') : '-' }}
                        </dd>
                    </div>
                </dl>

                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
                    <span>
                        Percobaan: {{ $record->attempts }}
                        @if ($record->synced_at)
                            · Tersinkron: {{ $record->synced_at->timezone(config('app.timezone'))->format('d M Y H:i') }}
                        @endif
                        @if ($record->cancelled_at)
                            · Dibatalkan: {{ $record->cancelled_at->timezone(config('app.timezone'))->format('d M Y H:i') }}
                        @endif
                    </span>
                    <a
                        href="{{ route('shopper.integrations.csa') }}"
                        class="font-medium text-primary-600 hover:underline dark:text-primary-400"
                    >
                        Buka Monitor & Konfigurasi CSA →
                    </a>
                </div>
            @else
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                    <span>
                        @if (! $configured)
                            Isi <code class="font-mono">CSA_BASE_URL</code> dan <code class="font-mono">CSA_SECRET_KEY</code> di <code class="font-mono">.env</code> untuk mengaktifkan pengiriman ke CSA.
                        @elseif (! $isPaid)
                            Pesanan belum lunas. Akan otomatis dikirim ke CSA setelah pembayaran terkonfirmasi.
                        @else
                            Pesanan belum tercatat di CSA. Klik <strong>Kirim ke CSA</strong> untuk mengirim manual.
                        @endif
                    </span>
                    <a
                        href="{{ route('shopper.integrations.csa') }}"
                        class="font-medium text-primary-600 hover:underline dark:text-primary-400"
                    >
                        Konfigurasi CSA →
                    </a>
                </div>
            @endif

            @if ($showPayload)
                <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-gray-900/60">
                    <div class="mb-2 text-xs font-semibold text-gray-700 dark:text-gray-300">
                        {{ $record?->request_payload ? 'Payload Terakhir yang Dikirim ke CSA' : 'Pratinjau Payload CSA (Siap Kirim)' }}
                    </div>
                    @if ($payloadPreviewError)
                        <p class="text-xs text-danger-600 dark:text-danger-400">{{ $payloadPreviewError }}</p>
                    @else
                        <pre class="max-h-72 overflow-auto text-xs font-mono text-gray-800 dark:text-gray-200">{{ $payloadPreview }}</pre>
                    @endif
                </div>
            @endif
        </div>
    </x-shopper::card>
</div>
