<div class="space-y-1 text-sm text-gray-600 dark:text-gray-300">
    <p>Stok SKU ini mengikuti isinya: {{ $contents }}. Ubah stok isinya, bukan stok SKU ini.</p>
    <a
        href="{{ route('shopper.products.bundles', filled($sku) ? ['cari' => $sku] : []) }}"
        wire:navigate
        class="inline-flex font-medium text-primary-600 hover:underline dark:text-primary-400"
    >
        Ubah isi di halaman Bundle
    </a>
</div>
