<?php

declare(strict_types=1);

return [

    'save' => ':Item berhasil disimpan',
    'create' => ':Item berhasil dibuat',
    'update' => ':Item berhasil diperbarui',
    'delete' => ':Item berhasil dihapus',
    'enabled' => ':Item telah berhasil diaktifkan',
    'disabled' => ':Item telah berhasil dinonaktifkan',
    'verified' => ':Item telah berhasil diverifikasi',
    'approved' => ':Item telah berhasil disetujui',
    'disapproved' => ':Item telah berhasil ditolak',
    'visibility' => ':Item telah berhasil diperbarui visibilitasnya',
    'saved' => 'Disimpan',

    'attributes' => [
        'remove' => 'Atribut telah berhasil dihapus',
        'enable' => 'Atribut telah berhasil diaktifkan',
        'disable' => 'Atribut telah berhasil dinonaktifkan',
    ],

    'auth' => [
        'password' => 'Kata sandi ini tidak cocok dengan catatan kami.',
    ],

    'analytics' => 'Konfigurasi analitik Anda telah berhasil diperbarui',

    'store_info' => 'Informasi toko telah berhasil diperbarui',

    'inventory' => [
        'removed' => 'Lokasi berhasil dihapus',
    ],

    'initialize' => 'Data toko tersimpan. Lanjutkan dengan zona, kurir, dan metode pembayaran di Pengaturan.',

    'legal' => 'Kebijakan hukum Anda telah berhasil diperbarui',

    'users_roles' => [
        'role_added' => 'Peran telah berhasil dibuat',
        'role_deleted' => 'Peran berhasil dihapus.',
        'admin_added' => 'Anggota tim berhasil ditambahkan',
        'admin_deleted' => 'Admin berhasil dihapus',
        'permission_add' => 'Izin baru telah dibuat dan ditambahkan ke peran ini',
        'permission_revoke' => 'Izin :permission telah dicabut dari peran ini',
        'permission_allow' => 'Izin :permission telah diberikan ke peran ini',
        'password_changed' => 'Anda telah berhasil memperbarui kata sandi Anda',
        'current_password' => 'Kata sandi saat ini salah.',
        'profile_update' => 'Profil Anda telah berhasil diperbarui',
        'two_factor_enabled' => 'Tinggal satu langkah: simpan kode pemulihan, lalu masukkan kode 6 digit dari aplikasi autentikator',
        'two_factor_disabled' => 'Autentikasi dua faktor dinonaktifkan',
        'two_factor_generate' => 'Kode pemulihan baru sudah dibuat. Kode yang lama tidak berlaku lagi',
    ],

    'orders' => [
        'archived' => 'Pesanan berhasil diarsipkan',
    ],

    'payment' => [
        'add' => 'Metode pembayaran telah berhasil disimpan',
        'update' => 'Metode pembayaran Anda telah berhasil diperbarui',
    ],

    'carrier' => [
        'add' => 'Kurir telah berhasil ditambahkan',
        'update' => 'Kurir telah berhasil diperbarui.',
    ],

    'products' => [
        'remove' => ':Item telah berhasil dihapus.',
    ],

    'unauthorized' => [
        'title' => 'Tidak Diizinkan',
        'body' => 'Anda tidak memiliki izin untuk melakukan tindakan ini.',
        'administrator_role' => 'Hanya administrator yang dapat mengelola peran administrator.',
        'customer_role' => 'Peran pelanggan tidak dapat dikelola dari pengaturan tim.',
        'administrator_only' => 'Hanya administrator yang dapat membuat atau menghapus izin.',
        'permission_scope' => 'Anda hanya dapat memberikan izin yang Anda miliki.',
        'protected_permission' => 'Panel memerlukan izin ini sehingga izin tidak dapat dihapus.',
    ],

];
