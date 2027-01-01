# Panduan Deployment & Operasional Production

Dokumen ini merangkum konfigurasi server production OceanMall (siap 500+ CCU & multi-node stateless), aturan PostgreSQL/MySQL, object storage S3/R2/MinIO, seeding awal, background worker, serta catatan upgrade rilis.

---

## 1. Arsitektur Production (500+ CCU / Multi-Node Ready)

Stack yang direkomendasikan untuk production:

- **App Server:** Laravel Octane dengan **FrankenPHP** di port `8087` (di belakang Nginx reverse proxy)
- **Database:** **PostgreSQL 17+** atau **MySQL 8.4+ / 9.x (InnoDB)**
- **Cache, Session, Queue, Lock:** **Redis** (`phpredis` direkomendasikan; `predis/predis` juga sudah tersedia)
- **File & Media Storage:** **S3 / Cloudflare R2 / MinIO** (`FILESYSTEM_DISK=s3`) agar node aplikasi 100% stateless
- **Background Processes:** Queue worker (`php artisan queue:work`) + Cron scheduler (`php artisan schedule:run`)

Pastikan server (Ubuntu/Debian) memiliki PHP **8.4** dengan ekstensi: `pdo_pgsql` atau `pdo_mysql`, `intl`, `gd`, `bcmath`, `zip`, `mbstring`, `exif`, serta `redis` (bila memakai `phpredis`).

---

## 2. Konfigurasi `.env` Production

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://oceanmall.id
APP_LOCALE=id
APP_TIMEZONE=Asia/Jakarta

# Reverse proxy tepercaya (Nginx/LB). Jangan pernah pakai '*' di production.
TRUSTED_PROXIES=127.0.0.1,::1

# Multi-node maintenance mode via Redis
APP_MAINTENANCE_DRIVER=cache
APP_MAINTENANCE_STORE=redis

# Octane (FrankenPHP)
OCTANE_SERVER=frankenphp
OCTANE_PORT=8087

# Session, Cache, Queue via Redis
SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_SECURE_COOKIE=true

QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=phpredis   # atau 'predis'
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
```

### Opsi Database A: PostgreSQL (Direkomendasikan)

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=oceanmall
DB_USERNAME=oceanmall
DB_PASSWORD=
```

### Opsi Database B: MySQL (InnoDB 8.4 / 9.x)

MySQL (InnoDB) didukung penuh dan diuji otomatis di CI (`Web PHPUnit (MySQL 8.4)` beserta replay concurrency lock).

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=oceanmall
DB_USERNAME=oceanmall
DB_PASSWORD=
```

Hal penting saat memakai MySQL:

- **Isolation level dikunci ke `READ COMMITTED`** oleh `config/database.php` (bukan bawaan InnoDB `REPEATABLE READ`). Kunci keranjang, checkout, dan stok bergantung padanya — jangan diubah via konfigurasi server atau `SET SESSION`. Wajib `binlog_format=ROW` (bawaan MySQL 5.7.7+; dengan `STATEMENT` setiap write akan gagal).
- **Tabel `cart_owner_locks`** menggantikan transaction-scoped advisory lock PostgreSQL. Migrasi mengisi **131.072 baris tetap** (~4 MB) yang hanya dikunci (`FOR UPDATE`), tidak pernah ditulis. **Jangan pernah `TRUNCATE` tabel ini.**
- Zona waktu koneksi otomatis mengikuti `DB_TIMEZONE` (default `+07:00`).
- MariaDB berbagi jalur kode yang sama, namun **belum diuji** di CI.
- Migrasi data antar-engine (PostgreSQL ↔ MySQL) tidak disediakan oleh repo ini.

---

## 3. Stateless Object Storage (S3 / Cloudflare R2 / MinIO)

Untuk deployment multi-node (atau agar media tidak hilang saat container/instance diganti), aktifkan `FILESYSTEM_DISK=s3`. Ketika diset ke `s3`, seluruh aset secara otomatis memakai object storage: media cPanel/Spatie MediaLibrary, upload sementara Livewire/Filament, bukti transfer bank, dan foto bukti retur/RMA (`App\Support\StorageDisk`).

```env
FILESYSTEM_DISK=s3
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=ap-southeast-3
AWS_BUCKET=oceanmall-media-public
# Custom domain publik / CDN (mis. Cloudflare R2 atau CloudFront):
AWS_URL=https://cdn.oceanmall.id
# Endpoint kustom untuk R2 / MinIO / Spaces / Biznet GIO (kosongkan untuk AWS S3 standar):
AWS_ENDPOINT=
AWS_USE_PATH_STYLE_ENDPOINT=false
# Set true untuk bucket modern tanpa ACL (AWS Bucket Owner Enforced / Cloudflare R2):
AWS_DISABLE_ACL=true

# Bucket privat (wajib) untuk bukti transfer, foto retur, dan livewire-tmp.
# Mewarisi kredensial, endpoint, dan AWS_DISABLE_ACL di atas.
AWS_PRIVATE_BUCKET=oceanmall-private
```

**Dua bucket wajib dipisah.** Pembeli membuka gambar langsung dari alamat bucket, jadi bucket gambar harus bisa dibaca siapa saja. Tanpa `AWS_PRIVATE_BUCKET`, bukti transfer dan foto retur masuk ke bucket yang sama dan ikut terbuka.

| | Bucket gambar (`AWS_BUCKET`) | Bucket privat (`AWS_PRIVATE_BUCKET`) |
| --- | --- | --- |
| Baca tanpa login | Ya | Tidak |
| Daftar isi, tulis, dan hapus tanpa login | Tidak | Tidak |
| CORS untuk domain toko | `GET` (pratinjau foto di cPanel) | `GET` dan `PUT` (cPanel mengunggah langsung dari browser) |
| Hapus otomatis | Tidak | Awalan `livewire-tmp/` setelah 1 hari |

Buat bucket privat dan isi `.env` lebih dulu, baru buka bucket gambar. Setiap lingkungan (staging, production) memakai bucket dan kunci sendiri, dan kuncinya hanya bisa membuka dua bucket itu.

Verifikasi kesiapan storage (wajib lulus di server production):

```bash
php artisan storage:check --write
```

Hasil yang benar: `[OK]` untuk `s3` dengan `visitors can open its images`, dan `[OK]` untuk `s3_private` dengan `refuses visitors`. Perintah ini gagal (exit code `1`) bila:

- file privat atau upload sementara masuk ke bucket gambar;
- salah satu disk tidak bisa ditulis, dibaca, atau dihapus;
- pengunjung tidak bisa membuka gambar, atau bisa membuka file privat;
- masih ada disk lokal saat `APP_ENV=production`.

`Could not load credentials` berarti `AWS_ACCESS_KEY_ID` atau `AWS_SECRET_ACCESS_KEY` kosong. Setelah mengubah `.env`, jalankan `php artisan config:clear` (atau `config:cache`) dan `php artisan queue:restart`, dan muat ulang Octane.

### Menyiapkan SeaweedFS

Dicoba pada SeaweedFS 4.40 (Desember 2026). Jalankan di `weed shell`; ganti `oceanmall-media` dan `oceanmall-private` bila nama bucketnya lain.

```
s3.bucket.create -name oceanmall-media
s3.bucket.create -name oceanmall-private
fs.configure -locationPrefix=/buckets/oceanmall-private/livewire-tmp/ -ttl=1d -apply

s3.user.create -name oceanmall-app
s3.bucket.access -name oceanmall-media -user oceanmall-app -access Read,Write,List,Tagging
s3.bucket.access -name oceanmall-private -user oceanmall-app -access Read,Write,List,Tagging

s3.bucket.access -name oceanmall-media -user anonymous -access Read
s3.bucket.access -name oceanmall-media -user anonymous -access Read
```

- **Perintah terakhir memang dijalankan dua kali.** Di server yang memakai berkas `-s3.config`, perintah pertama hanya membuat user `anonymous` dan gambar tetap 403. Izinnya baru berlaku setelah perintah kedua, tanpa mulai ulang server.
- `s3.user.create` menampilkan `Secret Key` satu kali saja. Simpan langsung ke `.env` server.
- `s3.bucket.access -name oceanmall-private -user anonymous` harus menjawab `Access: none`.
- Pakai `AWS_USE_PATH_STYLE_ENDPOINT=true`, `AWS_DISABLE_ACL=true`, dan `AWS_URL` berisi endpoint ditambah nama bucket gambar. Versi 4.40 mengabaikan ACL `public-read` per file, jadi izin baca harus dipasang di bucket.
- CORS tidak perlu diatur selama server memakai bawaannya, yaitu menerima semua asal.

### Memindahkan Server yang Sudah Berisi File

Foto produk, bukti transfer, dan foto retur yang lama tetap dibaca dari disk tempat mereka disimpan. Karena itu **jangan hapus folder `storage/`** setelah pindah; belum ada perintah yang menyalin file lama ke S3. Logo, sampul toko, dan foto profil staf dicari di disk yang aktif sekarang, jadi unggah ulang di cPanel.

---

## 4. Build, Seed Awal & Menjalankan Server

### Deploy & Start

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Hanya diperlukan jika masih memakai disk lokal (tidak perlu bila FILESYSTEM_DISK=s3)
php artisan storage:link

npm ci
npm run build

# Jalankan Octane di 127.0.0.1:8087 (diteruskan oleh Nginx reverse proxy)
npm run start -- --workers=20
```

> **Memuat ulang Octane setelah deploy:** jangan pakai `php artisan octane:reload` selama FrankenPHP 1.13 atau 1.14. Perintah itu membuat sebagian permintaan dijawab 503 selama pekerja baru dinyalakan ([php/frankenphp#2698](https://github.com/php/frankenphp/issues/2698); diukur di sini: 39 dari 180). Pakai baris ini dari folder aplikasi (0 dari 180):
>
> ```bash
> curl -fsS -X POST "http://localhost:$(php -r 'echo json_decode(file_get_contents("storage/logs/octane-server-state.json"), true)["state"]["adminPort"];')/frankenphp/workers/restart"
> ```

> **Panel admin lewat PHP-FPM:** arahkan `/cpanel` dan `/livewire` ke PHP-FPM, sisanya ke Octane. Shopper dan Livewire menyimpan data antar-permintaan: menu samping sempat kosong (diperbaiki dengan `RequestSidebarManager`), dan beberapa panel detail pesanan masih bisa berhenti mengirim isi di Octane. Di dalam blok `server` nginx, sebelum `location /`:
>
> ```nginx
> location ~ ^/(cpanel|livewire)(/|$) {
>     try_files $uri @admin_fpm;
> }
> location @admin_fpm {
>     include fastcgi_params;
>     fastcgi_pass unix:/run/php/php8.4-fpm.sock;
>     fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
>     fastcgi_param SCRIPT_NAME /index.php;
> }
> ```

### Jumlah Worker Web dan Provider yang Lambat

Worker web yang menunggu jawaban API kurir atau pembayaran tidak bisa melayani pengunjung lain. Dua angka ini harus cocok satu sama lain:

| Setelan | Isi | Tanpa disetel |
| --- | --- | --- |
| `--workers` | Jumlah worker web per server. Worker yang menunggu provider tidak memakai CPU, jadi jumlahnya boleh jauh di atas jumlah inti CPU. | 2 × inti CPU |
| `PROVIDER_MAX_WAITING` | Halaman yang boleh menunggu satu layanan provider pada saat yang sama. Isi seperempat dari jumlah worker semua server yang berbagi Redis. | 5 |

Semua layanan bersama-sama boleh menahan paling banyak dua kali `PROVIDER_MAX_WAITING`, jadi dengan perbandingan di atas separuh worker selalu melayani toko. Server 2 inti tanpa `--workers` hanya punya 4 worker: batas 5 tidak melindungi apa pun di sana.

Bila jatah penuh, pembeli berikutnya langsung mendapat pesan "coba lagi": kurir belum tampil, atau pesanan sudah dibuat dan pembayarannya dibuat ulang dari halaman pesanan. Callback pembayaran, antrean, dan perintah terjadwal tidak pernah dibatasi. Log mencatat `Provider calls are refused` paling sering sekali per menit per layanan. Bila pesan itu muncul padahal provider sehat, naikkan jumlah worker dan `PROVIDER_MAX_WAITING` bersama-sama.

Hasil ukur 2026-12-25 di Apple M4 (20 worker, 40 pengunjung halaman depan dan 40 pencarian wilayah bersamaan; bukan angka untuk VPS):

| API kurir | Halaman depan, sebelum | Halaman depan, sesudah |
| --- | --- | --- |
| Tidak dipanggil | 793 / detik | 816 / detik |
| Menjawab dalam 1 detik | 33 / detik | 573 / detik |
| Tidak menjawab | 1 / detik | 553 / detik |

Dua puluh worker itu memakai sekitar 670 MB RAM.

> **Wajib Maintenance Window saat Upgrade `2026_12_17_000100_enforce_unique_order_number`:** Jangan lakukan rolling deploy ketika migrasi ini belum terpasang. Migrasi menambahkan kolom `sh_orders.renumbered_from`, merenumber nomor pesanan duplikat (dengan mempertahankan pemilik `csa_sync_records`), lalu memasang indeks unik `sh_orders_number_unique`. Jika worker Octane/HTTP atau queue lama masih aktif saat migrasi berjalan, link invoice bertanda tangan lama yang belum kedaluwarsa bisa mengarah ke pesanan pelanggan lain, checkout lama masih memanggil `generate_number()`, dan worker CSA lama dapat berlomba dengan migrasi. Jalankan urutan berikut:
>
> ```bash
> # 1. Masuk maintenance mode & hentikan/drain semua worker HTTP/Octane, queue, dan scheduler lama
> php artisan down --retry=60
> php artisan queue:restart
> # Pastikan semua proses Octane/PHP-FPM dan queue:work lama sudah berhenti sebelum lanjut
>
> # 2. Deploy kode baru, build aset, dan jalankan migrasi
> composer install --no-dev --optimize-autoloader
> npm ci && npm run build
> php artisan migrate --force
>
> # 3. Bangun ulang cache konfigurasi, route (memuat route signed invoice baru), dan view
> php artisan config:cache
> php artisan route:cache
> php artisan view:cache
>
> # 4. Jalankan hanya worker HTTP/Octane & queue versi baru, lalu buka kembali trafik
> # (start Octane & Supervisor queue:work)
> php artisan up
> ```

> **Wajib Maintenance Window saat Upgrade `2026_12_22_000100_add_public_id_to_orders`:** Migrasi menambahkan kolom `sh_orders.public_id` (kode acak UUID untuk link pesanan di web), mengisinya untuk semua pesanan lama (termasuk yang terhapus lunak), lalu memasang indeks unik `sh_orders_public_id_unique`. Worker HTTP/Octane dan queue rilis lama masih membuat pesanan tanpa kode, dan link web, email, serta notifikasi pesanan seperti itu gagal dibuat (`php artisan migrate` tidak mengisinya lagi setelah migrasi tercatat selesai). Migrasi yang terputus di tengah jalan aman dijalankan lagi: hanya baris tanpa kode yang diisi. Pakai urutan yang sama dengan `2026_12_17_000100` di atas: `php artisan down`, hentikan semua worker lama, `migrate --force`, `route:cache`, lalu jalankan hanya worker versi baru dan `php artisan up`. Link lama yang memakai id angka (email, notifikasi, link pelacakan, return URL penyedia pembayaran) tetap berfungsi: pemilik pesanan diarahkan ke link berkode, orang lain mendapat 404.

> **Catatan `php artisan shopper:link`:** Jangan jalankan `php artisan shopper:link` pada `php artisan serve` lokal karena symlink `public/cpanel` akan menutupi route `/cpanel` dan menyebabkan 404. Di production dengan Nginx/Octane, biarkan symlink bawaan repo apa adanya. Symlink itu folder sungguhan bagi Nginx, jadi `/cpanel` butuh aturan di bagian berikut.

### Reverse Proxy di Depan Aplikasi (Nginx / Proxy Luar)

Hal-hal berikut wajib dipenuhi **di setiap proxy** antara pengunjung dan aplikasi: Nginx di depan Octane/PHP-FPM, dan proxy luar bila ada (load balancer, Nginx Proxy Manager, panel hosting). Ketiga gejala di bawah terjadi di staging pada 24 Desember 2026 dan hilang setelah pengaturan ini dipasang.

| Gejala | Penyebab | Yang dipasang |
|---|---|---|
| `/shop`, `/cart`, halaman produk dan kategori menjawab **502** saat dibuka langsung atau di-refresh; navigasi di dalam situs dan API tetap normal | Header respons halaman penuh berukuran 4–5 kB (header `Link` untuk preload aset ditambah cookie), di atas buffer bawaan Nginx (4k): `upstream sent too big header while reading response header from upstream` | Buffer header 16k di **setiap** proxy |
| `/cpanel` dialihkan ke `http://domain:8089/cpanel/`, lalu `/cpanel/` menjawab 403 | `public/cpanel` adalah folder (symlink aset Shopper), jadi Nginx menambahkan garis miring dengan skema dan port internalnya sendiri, dan folder itu tidak punya index | Aturan `/cpanel` dan `absolute_redirect off` |
| Setiap form menjawab **419** | Situs terbuka lewat `http://`, sedangkan cookie sesi hanya berlaku di HTTPS (`SESSION_SECURE_COOKIE=true`) sehingga browser tidak pernah menyimpannya | Pengalihan `http` ke `https` |

Tambahkan ke blok `server` Nginx yang meneruskan ke aplikasi:

```nginx
    # 1) Header respons aplikasi 4-5 kB: naikkan dari bawaan nginx (4k)
    proxy_buffer_size 16k;
    proxy_buffers 8 16k;
    proxy_busy_buffers_size 32k;
    fastcgi_buffer_size 16k;
    fastcgi_buffers 8 16k;
    fastcgi_busy_buffers_size 32k;

    # 2) Pengalihan buatan nginx tetap relatif, bukan http://domain:8089/...
    absolute_redirect off;

    # 3) http -> https menurut skema yang dilaporkan proxy luar
    set $to_https 0;
    if ($http_x_forwarded_proto = "http") { set $to_https 1; }
    if ($uri ~ "^/\.well-known/") { set $to_https 0; }
    if ($to_https) { return 301 https://$host$request_uri; }

    # 4) /cpanel adalah route aplikasi, bukan folder public/cpanel
    location = /cpanel  { return 302 /cpanel/dashboard; }
    location = /cpanel/ { return 302 /cpanel/dashboard; }
```

- Baris `proxy_*` dipakai Octane dan baris `fastcgi_*` dipakai PHP-FPM; yang tidak terpakai diabaikan.
- Bagian 2 dan 3 untuk Nginx yang berada di belakang proxy lain dan mendengarkan port internal. Bila Nginx ini sendiri yang memegang port 443, pengalihan ke HTTPS cukup dari blok `server` port 80 (`return 301 https://$host$request_uri;`).
- Bagian 3 mengandalkan proxy luar mengirim `X-Forwarded-Proto`; permintaan tanpa header itu tidak dialihkan. `/.well-known/` dikecualikan supaya penerbitan sertifikat lewat HTTP tetap berjalan.
- **Proxy luar butuh tiga baris `proxy_*` yang sama.** Di Nginx Proxy Manager, misalnya, tempatnya di *Proxy Hosts › edit host › Advanced › Custom Nginx Configuration*.
- Keputusan pemilik (24 Desember 2026): batas ini dinaikkan di proxy; aplikasi tidak membatasi header `Link` (`AddLinkHeadersForPreloadedAssets` di `bootstrap/app.php`). Karena itu setiap proxy baru di depan aplikasi wajib memakai buffer di atas.
- Browser menyimpan pengalihan 301: browser yang pernah membuka `/cpanel` sebelum aturan ini dipasang tetap melompat ke alamat lama sampai cache-nya dibersihkan.

Cek dari luar tanpa bergantung pada halaman aplikasi (`public/build` adalah folder, jadi Nginx membalas dengan pengalihan yang memuat ulang query sepanjang 5 kB):

```bash
curl -s -o /dev/null -w '%{http_code}\n' "https://DOMAIN-ANDA/build?pad=$(printf 'a%.0s' {1..5000})"
```

`301` berarti semua proxy meloloskan header di atas 4 kB. `502` berarti masih ada yang membatasi; tulisan di halaman error-nya (`nginx`, `openresty`) menunjukkan proxy yang menolak.

### Data Awal Production (`db:seed`)

Saat `APP_ENV=production`, `php artisan db:seed --force` (`DatabaseSeeder`) hanya mengisi:

1. Negara, mata uang `IDR`, sales channel, dan gudang default.
2. Katalog bawaan (Minimo, Rapa, Oraimo — brand, kategori, koleksi, atribut, produk + varian, harga, gambar, stok awal).
3. **Satu akun administrator** dari `ADMIN_EMAIL` dan `ADMIN_PASSWORD` (minimal 12 karakter). Dilewati otomatis bila sudah ada administrator, dan password tidak pernah ditimpa ulang. **Hapus `ADMIN_PASSWORD` dari `.env` setelah deploy pertama.**

Seeder demo (`DiscountSeeder`, `TestCustomerSeeder`) **ditolak otomatis** di production. Tidak ada seeder yang membuat pembeli, alamat, atau pesanan, juga di luar production: pelanggan hanya berasal dari pendaftaran. Info toko, metode pembayaran, kurir, zona, pajak, dan halaman legal diatur di `/cpanel`.

```bash
ADMIN_EMAIL=admin@domain-anda.id ADMIN_PASSWORD='password-panjang-dan-acak' php artisan db:seed --force
```

### Staging dan Host Bersama Lain (di Luar Production)

Di luar production `db:seed` membuat akun demo `admin@oceanmall.test` dengan kata sandi yang tertulis di repositori ini. Itu hanya aman di mesin developer, jadi seeder memakainya **hanya bila `APP_URL` adalah host lokal**: `localhost`, `127.x.x.x`, `[::1]`, `*.localhost`, atau `*.test`. Alamat LAN dan `*.local` tidak dihitung lokal.

Di host lain (staging, server demo, juga bila `APP_ENV=local`):

- **`APP_URL` wajib berisi domain publiknya.** Bila dibiarkan `http://localhost`, host itu dianggap mesin developer.
- Administrator dibuat dari `ADMIN_EMAIL` dan `ADMIN_PASSWORD`, sama seperti production. Bila sudah ada administrator, tidak ada akun yang dibuat dan tidak ada kata sandi yang ditimpa.
- `TestCustomerSeeder` tidak membuat apa pun. Penguji mendaftar sendiri; skrip `scripts/deploy-*.php` diberi akun itu lewat `DEPLOY_E2E_EMAIL` dan `DEPLOY_E2E_PASSWORD` (tanpa keduanya skrip berhenti untuk host yang bukan lokal).

Host yang sudah terlanjur di-seed dengan akun demo diperiksa dan dibereskan dengan:

```bash
php artisan accounts:demo-passwords
```

```bash
php artisan accounts:demo-passwords --rotate
```

Perintah pertama hanya melaporkan (kode keluar `1` bila masih ada akun berkata sandi bawaan di host bersama). Yang diperiksa: kedua akun demo dan **semua akun staf** (admin demo yang emailnya sudah diganti tetap membawa kata sandinya). Pelanggan lain tidak diperiksa.

`--rotate` memberi tiap akun itu kata sandi acak yang **ditampilkan sekali**. Token aplikasinya dihapus, sesi web-nya berakhir pada permintaan berikutnya, dan verifikasi dua langkahnya dicabut (selama kata sandinya publik, siapa pun bisa mendaftarkan perangkatnya sendiri). Akun yang kata sandinya sudah diganti tidak disentuh, kecuali akun demo dengan `--rotate --also-changed`, untuk akun demo yang kata sandinya diganti orang lain.

Jalankan `--rotate` langsung di terminal server, jangan dari skrip deploy: kata sandi barunya hanya muncul di keluaran perintah dan akan ikut tersimpan di log deploy. `db:seed` di host bersama juga memperingatkan akun yang masih memakai kata sandi bawaan.

---

## 5. Background Worker & Scheduler (Wajib Jalan)

**Queue worker wajib berjalan di semua instalasi**, termasuk toko tanpa provider eksternal: email verifikasi pendaftaran, notifikasi status pesanan, booking resi, dan sinkronisasi CSA semuanya berjalan via antrean. Tanpa worker, pelanggan baru tidak akan menerima email verifikasi (yang disyaratkan untuk checkout web).

| Proses | Perintah Production |
| --- | --- |
| Queue worker (Supervisor / systemd) | `php artisan queue:work --tries=3 --timeout=90` |
| Scheduler (Cron tiap menit) | `* * * * * cd /path/to/oceanmall && php artisan schedule:run >> /dev/null 2>&1` |

`--timeout` harus lebih kecil dari `retry_after` antrean (`DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER`, bawaan 150 detik). Bila sama atau lebih besar, atau `--timeout=0`, worker kedua mengambil pekerjaan yang masih dikerjakan worker pertama: satu email atau satu booking kurir bisa diproses dua kali.

### Jadwal & Perintah Operasional

Semua jadwal terdaftar di [`routes/console.php`](../routes/console.php) (dan service provider masing-masing modul). Perintah yang bergantung pada provider eksternal **otomatis tidak dijalankan** bila tidak ada provider terkonfigurasi.

| Command | Jadwal | Fungsi |
| --- | --- | --- |
| `shipping:fulfill-paid` | Tiap 5 menit | Mendaftarkan shipment order lunas yang belum punya resi ke driver `FulfillsShipments` |
| `orders:expire-unpaid` | Tiap 15 menit | Membatalkan order belum bayar melewati batas waktu & melepaskan stok (termasuk grace period lokal 24 jam untuk driver yang dimatikan) |
| `csa:sync-pending` | Tiap 15 menit (saat CSA aktif) | Retry antrean CSA gagal/`processing` stale & backfill pesanan yang belum terkirim ke CSA ERP |
| `shipping:refresh-tracking` | Tiap jam | Rekonsiliasi & tarik status tracking shipment yang masih berjalan |
| `komerce:capabilities` | Harian 00:05 (saat Komerce aktif) | Probe tier plan & produk aktif Komerce Collaborator |
| `shipping:sync-carriers` | Harian 00:15 | Sinkronisasi daftar kurir, logo, & status aktif dari provider pengiriman |
| `carts:prune` | Harian 02:30 | Menghapus keranjang terbengkalai (satu keranjang per transaksi via `CartLock`) |
| `providers:status` | Manual | Menampilkan 1 payment provider & 1 shipping provider aktif saat ini, dan memperingatkan gudang yang belum punya titik koordinat padahal penyedia pengiriman membutuhkannya (pembeli tidak mendapat kurir dari gudang itu; peringatan yang sama tampil di dasbor `/cpanel`) |
| `accounts:demo-passwords [--rotate]` | Manual | Melaporkan akun demo (`admin@oceanmall.test`, `customer@oceanmall.test`) dan akun staf yang masih memakai kata sandi bawaan; `--rotate` menggantinya dengan kata sandi acak |
| `storage:check [--write]` | Manual | Verifikasi disk `media`, `private`, dan `livewire_tmp` (S3/R2/MinIO/SeaweedFS), termasuk bucket privat yang terpisah; `--write` juga membuka file uji sebagai pengunjung |
| `csa:status` | Manual | Diagnostik status, pemetaan bank/gudang/reason, warning kesiapan, & statistik antrean CSA |
| `komerce:uat` | Manual | Skor kesiapan UAT Komerce Payment & RajaOngkir/Delivery |
| `xendit:status` | Manual | Status konfigurasi, mode test/live, dan URL webhook Xendit |

### Pemantauan Error (Sentry)

Error yang dicatat Laravel (halaman, API aplikasi, `/cpanel`, antrean, jadwal) dan error di browser pembeli dikirim ke project `oceanmall-web` di organisasi Sentry `developer-hof`. Tanpa DSN tidak ada yang dikirim. Yang bukan kerusakan tidak dilaporkan: isian yang salah, halaman yang tidak ada, provider yang sedang penuh (`ProviderBusy`), dan koneksi pembeli yang putus.

```env
SENTRY_LARAVEL_DSN=   # Sentry > Settings > Projects > oceanmall-web > Client Keys (DSN)
SENTRY_AUTH_TOKEN=    # Sentry > Settings > Organization Tokens; rahasia, hanya untuk `npm run build`
```

```bash
php artisan config:cache    # atau config:clear bila server tidak memakai cache konfigurasi
php artisan queue:restart   # worker lama belum mengenal DSN-nya; muat ulang Octane juga
php artisan sentry:test     # harus muncul di Sentry dalam satu menit; ini hanya membuktikan sambungannya
```

- **Nama lingkungan:** `production` bila `APP_ENV=production`, selain itu `staging`. Isi `SENTRY_ENVIRONMENT` hanya untuk nama lain.
- **Rilis:** commit yang terpasang, dibaca dari folder `.git`. Server tanpa folder itu mengisi `SENTRY_RELEASE` saat deploy, sebelum `config:cache`.
- **Yang dikirim:** jenis error dan kalimat pertamanya (paling panjang 500 karakter), baris kode, alamat halaman, metode, jenis dan versi browser (hanya untuk error di browser), versi server, nama perintah, dan langkah sebelumnya (alamat dan status panggilan provider, query SQL tanpa nilainya). Laporan ditulis ulang dari daftar itu (`App\Support\ErrorReport`, `resources/js/lib/error-reports-client.ts`); hal lain tidak ikut, juga bila versi SDK baru mulai mengumpulkannya.
- **Yang diganti `[disaring]` di dalam kalimat:** email, nomor telepon, token, kunci API kita, semua kata yang diisi pengunjung pada permintaan itu, dan kalimat jawaban provider sejak kata pertamanya (`App\Support\ProviderAnswers`). Kalimat lengkapnya tetap ada di log server.
- **Yang tidak bisa dikenali:** nama atau alamat yang hanya dibaca dari database, dan nama di dalam error JavaScript. Jangan menulisnya di pesan exception.
- **Alamat IP dan kota:** laporan dari browser dikirim langsung ke Sentry, jadi server Sentry melihat IP dan jenis browser pengunjung saat menerimanya. Laporannya meminta IP tidak disimpan. Dua setelan project (Settings > Projects > oceanmall-web > Security & Privacy) sudah menyala sejak 2026-12-26, jangan dimatikan: "Prevent Storing of IP Addresses", dan aturan Advanced Data Scrubbing `[Remove] [Anything] from [$user.geo.**]`. Tanpa aturan kedua Sentry tetap menyimpan perkiraan kota pengunjung dari IP-nya. Project baru perlu disetel sama.
- **Kode asli di error browser:** dengan `SENTRY_AUTH_TOKEN` di `.env`, `npm run build` mengirim source map ke Sentry, sehingga error menunjuk ke berkas `.vue` dan barisnya. Tanpa token, error tetap masuk tetapi hanya menunjuk ke berkas hasil build. Source map tidak pernah ditulis ke `public/build`. Bila Sentry tidak bisa dihubungi, build tetap selesai dengan peringatan `Source maps did not reach Sentry`.
- **Yang belum dikirim:** jejak kecepatan (tracing) dan log. Error di aplikasi HP dilaporkan ke project terpisah, `oceanmall-mobile`, hanya dari build rilis yang diberi `EXPO_PUBLIC_SENTRY_DSN` (`mobile/README.md`, "Laporan error (Sentry)").

---

## 6. Pengujian Database Production (PostgreSQL & MySQL Race Replays)

```bash
# MySQL suite lengkap
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=oceanmall_test DB_USERNAME=root DB_PASSWORD= \
  php -d memory_limit=1G vendor/bin/phpunit

# MySQL + row-lock concurrency race replays (2 proses PHP paralel)
# Hanya berjalan pada loopback host + DB bernama *_test atau *_phpunit;
# user MySQL butuh hak PROCESS dan SELECT pada performance_schema.
OCEANMALL_PG_CONCURRENCY_TEST=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=oceanmall_test DB_USERNAME=root DB_PASSWORD= \
  php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Checkout

# PostgreSQL suite lengkap
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=oceanmall_test DB_USERNAME=oceanmall DB_PASSWORD=... \
  php -d memory_limit=1G vendor/bin/phpunit
```

---

## 7. Catatan Upgrade Rilis (Historis)

### A. Upgrade ke Provider-Neutral Shipping (`2026_11_18_000100` – `000400`)

Migrasi bersifat **expand-only** (tidak ada kolom yang dihapus/di-rename):

- `000100`: Menyalin `sh_inventories.rajaongkir_origin_id` ke tabel `inventory_shipping_origins` (per driver).
- `000200`: Menambah kolom nullable `order_shipments.driver` dan `external_reference` (di-backfill).
- `000300`: Menyalin key alamat `rajaongkir_*` ke key netral (`destination_id`, `destination_label`, `pin_point`, `destination_driver`).
- `000400`: Menambah `order_shipments.carrier_id` dan memindahkan URL CDN Komerce lama ke `metadata.provider_logo_url_backup`.

**Urutan deploy:** `php artisan migrate` → naikkan instance web baru → **ganti seluruh queue worker sekaligus** (jangan campur worker lama & baru). Job antrean lama (`App\Jobs\CreateRajaOngkirDeliveryForShipment`) tetap jalan via `KomerceServiceProvider::LEGACY_CLASSES`.

### B. Upgrade Klaim Mutasi Bank (`2026_12_12_000200_create_payment_claims_table`)

Membuat tabel `payment_claims` agar satu referensi mutasi bank & satu file bukti transfer hanya dapat melunasi satu pesanan (`ClaimBankTransfer`), termasuk backfill riwayat lama.

**Wajib deploy stop-the-world:**

1. `php artisan down`, hentikan semua HTTP worker (Octane/PHP-FPM) dan queue worker lama.
2. Deploy kode baru, jalankan `php artisan migrate --force`.
3. Jalankan kembali HTTP worker dan queue worker baru, lalu `php artisan up`.

Data lama yang tidak bisa dicocokkan dicatat di log dengan prefix `payment_claims backfill:` tanpa menghentikan migrasi. Setelah file bukti yang sempat tidak terbaca pulih, jalankan ulang backfill-nya secara idempoten:

```bash
php artisan tinker --execute="(require database_path('migrations/2026_12_12_000200_create_payment_claims_table.php'))->up();"
```

Catatan aturan bisnis: pelunasan COD tidak masuk `payment_claims` (satu setoran kurir mencakup banyak pesanan), dan klaim mutasi **tidak pernah dilepas** meskipun order di-refund.

### C. Klaim Mutasi Tanpa Tanda Baca (`2026_12_25_000100_claim_bank_references_without_punctuation`)

Tanda baca tidak lagi dihitung dalam referensi mutasi: `QA.ADMINA.MUT.0001` dan `QA-ADMINA-MUT-0001` adalah satu mutasi (`ClaimBankTransfer::key()`). Migrasi ini mengklaim ulang referensi setiap transfer yang sudah dikonfirmasi dalam bentuk tanpa tanda baca.

**Tidak boleh rolling deploy.** Rilis lama hanya mengklaim bentuk lama (tanda baca ikut dihitung). Selama kedua rilis berjalan bersamaan, `QA-ADMINA-MUT-0001` di rilis lama dan `QA.ADMINA.MUT.0001` di rilis baru melunasi dua pesanan dengan satu mutasi. Pakai urutan yang sama dengan bagian B: hentikan semua HTTP dan queue worker lama, jalankan `php artisan migrate --force`, lalu jalankan worker baru.

Jika rilis lama sempat mengonfirmasi transfer setelah migrasi, jalankan ulang backfill (idempoten):

```bash
php artisan tinker --execute="(require database_path('migrations/2026_12_25_000100_claim_bank_references_without_punctuation.php'))->up();"
```

Referensi yang sempat melunasi dua pesanan karena beda tanda baca dicatat di log dengan prefix `payment_claims punctuation backfill:`; cocokkan dengan mutasi rekening.

### D. Bundle SKU (`2026_12_30_000100` – `000300`)

Tiga migrasi expand-only, satu tabel masing-masing: `bundle_components`, tiga kolom `bundle_*` di `sh_inventory_histories`, dan `bundle_contents` di `sh_order_items`. Rilis lama tidak membaca satu pun, jadi migrasi boleh jalan saat pesanan masuk; migrasi yang gagal bisa dijalankan lagi. **Urutannya:** `php artisan migrate --force` → ganti setiap worker di setiap salinan (HTTP/Octane, PHP-FPM, queue worker, scheduler) → lupakan pilihan kurir yang disimpan rilis lama (langkah di bawah) → baru tautkan bundle pertama (halaman Bundle atau impor CSV). Selama satu worker rilis lama masih jalan, bundle merusak stok: rilis lama yang membatalkan pesanan bundle mengembalikan unitnya ke stok SKU bundle itu sendiri, sehingga isinya tidak pernah kembali, dan rilis lama yang menerima pesanan bundle backorder tidak mengambil isi apa pun.

**Lupakan pilihan kurir rilis lama sebelum bundle pertama ditautkan.** Rencana pengiriman yang disimpan saat kurir dipilih di rilis ini mencatat isi setiap bundle di keranjang (`allocation_plan.bundles`, juga untuk keranjang tanpa bundle). Rencana dari rilis lama tidak punya catatan itu (null), jadi halaman checkout dan `CreateOrder` tidak memeriksanya. Keranjang yang kurirnya dipilih sebelum deploy, lalu bundle-nya ditautkan ulang, masih bisa dipesan dengan isi yang tidak pernah dikonfirmasi pembeli. Setelah setiap worker menjalankan rilis ini (worker rilis lama masih menyimpan rencana tanpa catatan itu), jalankan sekali per database:

```bash
php artisan tinker --execute='App\Models\CartCheckout::query()->whereIn("cart_id", Shopper\Cart\Models\Cart::query()->whereNull("completed_at")->select("id"))->lazyById()->reject(fn ($c) => is_string($c->allocation_plan["bundles"] ?? null))->each(fn ($c) => $c->dropDelivery());'
```

Perintah ini hanya menyentuh keranjang terbuka yang rencananya tidak mencatat bundle, termasuk pilihan kurir tanpa rencana. Kurir dan rencananya dilupakan, alamat tetap, dan revisi checkout naik (`CartCheckout::dropDelivery()`, tulisan yang sama dengan checkout yang membuang kurir basi, dan tidak menulis apa pun bila checkout berubah di tengah jalan). Pembeli itu memilih kurir lagi, di web juga metode bayarnya. Pembayaran kartu yang sudah disiapkan untuk checkout itu ditolak saat kembali dan dananya dikembalikan, karena kurirnya bukan lagi yang dibayar. Perintah ini aman diulang. Periksa hasilnya, harus `0`:

```bash
php artisan tinker --execute='echo App\Models\CartCheckout::query()->whereIn("cart_id", Shopper\Cart\Models\Cart::query()->whereNull("completed_at")->select("id"))->whereNotNull("shipping_option")->get()->reject(fn ($c) => is_string($c->allocation_plan["bundles"] ?? null))->count(), PHP_EOL;'
```

**Sebelum rollback ke rilis sebelumnya:** (1) ekspor CSV di halaman Bundle dan simpan, karena `migrate:rollback` menghapus tautan dan catatan isi setiap pesanan; (2) batalkan di rilis ini pesanan terbuka berisi bundle yang memang harus batal, karena setelah rollback pembatalannya mengembalikan unit ke SKU bundle, bukan ke isinya; (3) lepas setiap bundle; (4) hitung stok fisik SKU bundle dan isinya, lalu isi stok SKU bundle di halaman produk (stok sendirinya dikosongkan saat ditautkan, jadi 0 setelah dilepas). Baru setelah itu rollback dengan `php artisan migrate:rollback --step=3 --force` dan jalankan rilis lama. Setelah naik lagi ke rilis ini, impor CSV yang disimpan.
