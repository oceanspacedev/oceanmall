<div>
    <x-shopper::card>
        <x-slot:title>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <x-heroicon-o-building-office-2 class="size-5 shrink-0 text-gray-400 dark:text-gray-500" aria-hidden="true" />
                    <x-filament::section.heading class="font-heading font-semibold text-gray-950 dark:text-white">
                        Sinkronisasi CSA
                    </x-filament::section.heading>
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

                <div class="flex flex-wrap items-center gap-2">
                    @if ($canPush)
                        <x-filament::button
                            type="button"
                            wire:click="syncNow"
                            wire:loading.attr="disabled"
                            color="primary"
                            icon="heroicon-o-arrow-up-tray"
                            size="xs"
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
                            size="xs"
                        >
                            <span wire:loading.remove wire:target="cancelInCsa">Batalkan di CSA</span>
                            <span wire:loading wire:target="cancelInCsa">Membatalkan…</span>
                        </x-filament::button>
                    @endif

                    <x-filament::button
                        type="button"
                        wire:click="togglePayload"
                        color="gray"
                        size="xs"
                    >
                        {{ $showPayload ? 'Tutup Payload' : 'Lihat Payload' }}
                    </x-filament::button>
                </div>
            </div>
        </x-slot:title>

        <div class="space-y-4">
            @if ($successMessage)
                <x-shopper::alert color="success" icon="heroicon-o-check-circle" :message="$successMessage" />
            @endif

            @if ($errorMessage || $record?->last_error)
                <x-shopper::alert
                    color="danger"
                    icon="heroicon-o-exclamation-circle"
                    title="Error CSA"
                    :message="$errorMessage ?: $record?->last_error"
                />
            @endif

            @if (count($splitWarehouses ?? []) > 1)
                <x-shopper::alert
                    color="warning"
                    icon="heroicon-o-exclamation-triangle"
                    title="Pesanan Split Multi-Gudang"
                    :message="'API CSA hanya menerima 1 kode gudang (cwhseid) per dokumen. Pesanan ini dikirim dari: '.implode(', ', $splitWarehouses).' (header memakai gudang utama pertama).'"
                />
            @endif

            @if ($record)
                <div class="grid gap-4 sm:grid-cols-2 2xl:grid-cols-4">
                    <x-shopper::description-list.item icon="phosphor-receipt" heading="Nomor Dokumen CSA">
                        <span class="om-mono font-semibold text-gray-900 dark:text-white">
                            {{ $record->csa_document_number ?: '-' }}
                        </span>
                    </x-shopper::description-list.item>
                    <x-shopper::description-list.item icon="phosphor-key" heading="Referensi POS">
                        <span class="om-mono text-gray-900 dark:text-white">
                            {{ $record->pos_reference }}
                        </span>
                    </x-shopper::description-list.item>
                    <x-shopper::description-list.item icon="heroicon-o-building-storefront" heading="Site / Gudang CSA">
                        {{ trim(implode(' · ', array_filter([$record->csa_site_id, $record->csa_warehouse_id]))) ?: '-' }}
                    </x-shopper::description-list.item>
                    <x-shopper::description-list.item icon="phosphor-user-circle" heading="Customer CSA">
                        {{ $record->csa_customer_id ? $record->csa_customer_id.($record->csa_customer_name ? " ({$record->csa_customer_name})" : '') : '-' }}
                    </x-shopper::description-list.item>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
                    <span>
                        Percobaan: {{ $record->attempts }}
                        @if ($record->synced_at)
                            · Tersinkron: {{ $record->synced_at->timezone(config('app.timezone'))->translatedFormat('d M Y H:i') }}
                        @endif
                        @if ($record->cancelled_at)
                            · Dibatalkan: {{ $record->cancelled_at->timezone(config('app.timezone'))->translatedFormat('d M Y H:i') }}
                        @endif
                    </span>
                    <x-shopper::link
                        :href="route('shopper.integrations.csa')"
                        class="font-medium text-primary-600 underline dark:text-primary-400"
                    >
                        Buka Monitor &amp; Konfigurasi CSA &rarr;
                    </x-shopper::link>
                </div>
            @else
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                    <span>
                        @if (! $configured)
                            Isi <code class="om-mono">CSA_BASE_URL</code> dan <code class="om-mono">CSA_SECRET_KEY</code> di <code class="om-mono">.env</code> untuk mengaktifkan pengiriman ke CSA.
                        @elseif (! $isPaid && $apiType !== 'bso_x')
                            Pesanan belum lunas. Akan otomatis dikirim ke CSA setelah pembayaran terkonfirmasi.
                        @elseif (! $isPaid)
                            Pesanan belum lunas (mode <code class="om-mono">bso_x</code> dapat dikirim sebagai Sales Order tanpa paymentInfo). Klik <strong>Kirim ke CSA</strong> untuk mengirim manual.
                        @else
                            Pesanan belum tercatat di CSA. Klik <strong>Kirim ke CSA</strong> untuk mengirim manual.
                        @endif
                    </span>
                    <x-shopper::link
                        :href="route('shopper.integrations.csa')"
                        class="font-medium text-primary-600 underline dark:text-primary-400"
                    >
                        Konfigurasi CSA &rarr;
                    </x-shopper::link>
                </div>
            @endif

            @if ($record?->isSynced() && ($eligibleReturns ?? collect())->isNotEmpty())
                <div class="space-y-2 border-t border-gray-100 pt-3 dark:border-white/10">
                    <p class="text-xs font-semibold text-gray-700 dark:text-gray-300">
                        Retur Penjualan CSA (bjual_x · qty minus)
                    </p>
                    <div class="space-y-2">
                        @foreach ($eligibleReturns as $rma)
                            @php($rmaRec = ($returnRecords ?? collect())->get('rma-'.$rma->id))
                            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-gray-50 px-3 py-2 text-xs dark:bg-gray-900/60">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium text-gray-900 dark:text-white">RMA #{{ $rma->id }}</span>
                                    <span class="text-gray-500 dark:text-gray-400">({{ $rma->status }})</span>
                                    @if ($rmaRec?->isSynced())
                                        <x-filament::badge color="success" size="sm">
                                            Tersinkron · {{ $rmaRec->csa_document_number }}
                                        </x-filament::badge>
                                    @elseif ($rmaRec?->isCancelled())
                                        <x-filament::badge color="gray" size="sm">Dibatalkan</x-filament::badge>
                                    @elseif ($rmaRec?->status === 'failed')
                                        <x-filament::badge color="danger" size="sm">Gagal</x-filament::badge>
                                    @else
                                        <x-filament::badge color="warning" size="sm">Belum Dikirim</x-filament::badge>
                                    @endif
                                </div>
                                @if (($canManage ?? false) && $configured && ($rmaRec === null || $rmaRec->canPush()))
                                    <x-filament::button
                                        type="button"
                                        wire:click="syncReturn({{ $rma->id }})"
                                        wire:loading.attr="disabled"
                                        color="warning"
                                        size="xs"
                                    >
                                        Kirim Retur ke CSA
                                    </x-filament::button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($showPayload)
                <div class="space-y-2 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-200 dark:bg-gray-950 dark:ring-white/10">
                    <div class="text-xs font-semibold text-gray-700 dark:text-gray-300">
                        {{ $record?->request_payload ? 'Payload Terakhir yang Dikirim ke CSA' : 'Pratinjau Payload CSA (Siap Kirim)' }}
                    </div>
                    @if ($payloadPreviewError)
                        <p class="text-xs text-danger-600 dark:text-danger-400">{{ $payloadPreviewError }}</p>
                    @else
                        <pre class="overflow-x-auto text-xs om-mono text-gray-800 dark:text-gray-200">{{ $payloadPreview }}</pre>
                    @endif
                </div>
            @endif
        </div>
    </x-shopper::card>
</div>
