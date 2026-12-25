<?php

declare(strict_types=1);

return [

    'menu' => 'Pengaturan',
    'single' => 'pengaturan',

    'empty_country_selector' => 'Silakan pilih negara',
    'logo_description' => 'Logo toko Anda yang akan terlihat di situs Anda. Aset ini akan muncul di faktur Anda.',
    'confirm_password_content' => 'Demi keamanan Anda, silakan konfirmasi kata sandi Anda untuk melanjutkan.',

    'general' => [
        'title' => 'Pengaturan Toko',
        'store_details' => 'Detail toko',
        'store_detail_summary' => 'Pelanggan Anda akan menggunakan informasi ini untuk menghubungi Anda.',
        'email_helper' => 'Pelanggan Anda akan menggunakan alamat ini jika mereka perlu menghubungi Anda.',
        'phone_number_helper' => 'Pelanggan Anda akan menggunakan nomor telepon ini jika mereka perlu menelpon Anda secara langsung.',
        'assets' => 'Aset',
        'assets_summary' => 'Logo dan gambar sampul toko Anda yang akan terlihat di situs Anda. Aset ini akan muncul di faktur Anda.',
        'store_address' => 'Alamat toko',
        'store_address_summary' => 'Alamat ini akan muncul di faktur Anda. Anda dapat mengedit alamat yang digunakan.',
        'store_currency' => 'Mata uang toko',
        'social_links' => 'Tautan sosial',
        'social_links_summary' => 'Informasi tentang berbagai akun Anda di jejaring sosial. Pengguna akan dapat menghubungi Anda secara langsung di halaman resmi Anda.',
    ],

    'location' => [
        'menu' => 'Lokasi',
        'single' => 'lokasi',
        'description' => 'Kelola tempat Anda menyimpan stok inventaris, memproses pesanan, dan menjual produk.',
        'count' => 'Anda memiliki :count lokasi yang dikonfigurasi.',
        'add' => 'Tambah lokasi',
        'detail' => 'Detail',
        'detail_summary' => 'Berikan nama singkat untuk lokasi ini agar mudah diidentifikasi. Anda akan melihat nama ini di area seperti produk.',
        'address' => 'Alamat lokasi',
        'address_summary' => 'Informasi lengkap lokasi Anda. Harap berikan informasi yang valid agar dapat diakses oleh pelanggan Anda.',
        'set_default' => 'Tetapkan sebagai lokasi default',
        'set_default_summary' => 'Inventaris di lokasi ini tersedia untuk dijual secara online dan akan digunakan sebagai default',
        'priority_summary' => 'Nilai yang lebih rendah dipenuhi terlebih dahulu saat mengalokasikan stok di beberapa lokasi.',
        'is_default' => 'Ini adalah lokasi default Anda. Untuk mengubah apakah Anda memproses pesanan online dari lokasi ini, pilih lokasi default lain terlebih dahulu.',
        'shipping_origin' => 'Origin pengiriman',
        'shipping_origin_summary' => 'Titik keberangkatan paket dari gudang ini. Koordinat dipakai kurir yang butuh titik jemput; ID origin penyedia hanya muncul saat penyedia pengiriman seperti itu aktif.',
        'shipping_origin_id' => 'ID origin :provider',
        'shipping_origin_helper' => 'ID area dari pencarian destinasi :provider. Wajib agar checkout menampilkan tarif :provider dari gudang ini. Kosongkan untuk diisi otomatis dari alamat lokasi.',
        'latitude_helper' => 'Koordinat lintang gudang, untuk kurir yang butuh titik jemput. Contoh: -6.7366. Titik yang disalin dari Google Maps ("-6.7366, 108.5414") boleh ditempel di sini: bujurnya terisi sendiri.',
        'longitude_helper' => 'Koordinat bujur gudang, untuk kurir yang butuh titik jemput. Contoh: 108.5414',
        'latitude_required_helper' => 'Wajib diisi: penyedia pengiriman yang aktif menghitung ongkir dan menjemput paket dari titik ini. Tanpa koordinat, pembeli tidak mendapat pilihan kurir. Contoh: -6.7366. Titik yang disalin dari Google Maps ("-6.7366, 108.5414") boleh ditempel di sini: bujurnya terisi sendiri.',
        'longitude_required_helper' => 'Wajib diisi bersama latitude. Contoh: 108.5414',
        'latitude_invalid' => 'Lintang harus berupa derajat desimal antara -90 dan 90. Contoh: -6.7366',
        'longitude_invalid' => 'Bujur harus berupa derajat desimal antara -180 dan 180. Contoh: 108.5414',
        'pin_point_incomplete' => 'Isi lintang dan bujur dua-duanya, atau kosongkan keduanya.',
    ],

    'analytics' => [
        'google' => 'Google Analytics',
        'google_description' => 'Google Analytics memungkinkan Anda melacak pengunjung situs Anda dan menghasilkan laporan yang akan membantu pemasaran Anda.',
        'gtag' => 'Google Tag Manager',
        'gtag_description' => 'Google Tag Manager memungkinkan pengelola pemasaran menambahkan tag (Analytics, remarketing, dll.) dengan mudah',
        'pixel' => 'Facebook Pixel',
        'pixel_description' => 'Facebook Pixel membantu Anda membuat kampanye iklan untuk menemukan pelanggan baru yang paling mirip dengan pembeli Anda.',
        'no_json' => 'Tidak ada file json yang ditambahkan',
    ],

    'legal' => [
        'title' => 'Kebijakan hukum',
        'refund' => 'Kebijakan pengembalian dana',
        'privacy' => 'Kebijakan privasi',
        'shipping' => 'Kebijakan pengiriman',
        'terms_of_use' => 'Syarat penggunaan',
        'summary' => 'Tentukan :policy yang akan mengikat semua pengguna dan konsumen produk di toko Anda.',
    ],
];
