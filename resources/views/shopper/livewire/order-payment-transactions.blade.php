<div class="space-y-4">
    <div class="flex items-center justify-between gap-2">
        <x-shopper::section-heading
            title="Riwayat Transaksi Pembayaran"
            description="Tagihan, dana masuk, pengembalian dana, dan percobaan yang gagal."
        />
        <x-filament::badge size="sm" color="gray">
            {{ $transactionsCount }} catatan
        </x-filament::badge>
    </div>

    {{ $this->table }}
</div>
