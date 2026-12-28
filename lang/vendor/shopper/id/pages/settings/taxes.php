<?php

declare(strict_types=1);

return [

    'title' => 'Pajak',
    'single' => 'Zona Pajak',
    'description' => 'Kelola zona pajak, tarif, dan perilaku pajak untuk toko Anda.',
    'add_action' => 'Tambah zona pajak',
    'empty_heading' => 'Tidak ada zona pajak',
    'empty_detail_heading' => 'Tidak ada zona pajak yang dipilih',
    'empty_detail_description' => 'Pilih zona pajak untuk melihat detail dan tarifnya.',
    'inclusive' => 'Termasuk pajak',
    'exclusive' => 'Tidak termasuk pajak',
    'inclusive_help' => 'Aktifkan bila harga yang ditulis di produk sudah termasuk PPN.',
    'tax_behavior' => 'Perilaku pajak',
    'provider' => 'Penyedia pajak',
    'system_default' => 'Sistem (default)',
    'province_code' => 'Kode Provinsi / Negara Bagian',
    'province_code_help' => 'Kode subdivisi ISO 3166-2 (misalnya ID-JB untuk Jawa Barat).',
    'name_help' => 'Nama tampilan opsional untuk zona ini (misalnya Jawa Barat).',

    'rates' => [
        'title' => 'Tarif Pajak',
        'add' => 'Tambah Tarif',
        'add_heading' => 'Tarif pajak untuk :name',
        'update' => 'Perbarui :name',
        'rate' => 'Tarif',
        'empty_heading' => 'Tidak ada tarif yang dikonfigurasi',
        'default_help' => 'Dipakai untuk semua barang yang tidak punya tarif khusus.',
        'combinable' => 'Dapat digabungkan',
        'combinable_help' => 'Izinkan tarif ini untuk ditumpuk dengan tarif zona induk.',
    ],

    'overrides' => [
        'add' => 'Tambah tarif khusus',
        'add_heading' => 'Tarif khusus untuk :name',
        'update' => 'Perbarui tarif khusus :name',
        'description' => 'Tarif khusus berlaku untuk produk, tipe produk, atau kategori tertentu.',
        'targets' => 'Berlaku untuk',
        'targets_help' => 'Pilih produk, tipe produk, atau kategori yang memakai tarif khusus ini.',
        'target_type' => 'Jenis',
        'target_value' => 'Pilihan',
        'add_target' => 'Tambah pilihan',
        'product_types' => 'Tipe produk',
        'products' => 'Produk',
        'categories' => 'Kategori',
    ],

];
