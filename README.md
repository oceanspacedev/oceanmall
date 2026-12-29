# OceanMall

Platform e-commerce full-stack berbasis **Laravel 13** + **Shopper 2.13** (Filament/Livewire) dengan storefront **Inertia.js 3 + Vue 3**, Customer REST API (`/api/v1` Sanctum), aplikasi mobile **Expo** (`mobile/`), dan ekosistem integrasi pembayaran, pengiriman, serta **CSA ERP** yang modular (*plug-and-play*).

---

## Tech Stack

| Layer | Teknologi |
| --- | --- |
| **Backend** | PHP **8.4**, Laravel **13.8+**, Shopper **2.13.0**, Laravel Fortify (auth + 2FA), Laravel Sanctum (`/api/v1`) |
| **Storefront Web** | Inertia.js 3, Vue 3, TypeScript, Tailwind CSS 4, Vite 8, Laravel Wayfinder, Reka UI, PWA (`vite-plugin-pwa`) |
| **Admin Panel** | Shopper + Filament / Livewire di `/cpanel` (prefix via `SHOPPER_PREFIX`) |
| **Mobile App** | Expo Router + React Native + NativeWind + React Native Reusables di [`mobile/`](mobile/README.md) |
| **Database** | PostgreSQL 17+ atau MySQL 8.4+ / 9.x InnoDB (Production) · SQLite (Local Dev) |
| **Runtime & Infra** | Laravel Octane (FrankenPHP `:8087`), Redis (cache/session/queue/lock), S3 / Cloudflare R2 / MinIO (`FILESYSTEM_DISK=s3`) |

---

## Fitur Utama

- **Storefront:** Beranda, katalog produk & varian, kategori, koleksi, pencarian, promo/kupon, ulasan terverifikasi, notifikasi, multi-zona & mata uang, alokasi stok multi-gudang, serta split shipment.
- **Cart & Checkout:** Keranjang tamu ↔ akun otomatis sinkron (web & mobile berbagi satu keranjang aktif), *Buy Now*, validasi stok & harga atomic (tahan race condition pada PostgreSQL & MySQL InnoDB), 2FA web + mobile, dan klaim mutasi bank unik (`payment_claims`).
- **Akun Pelanggan:** Riwayat & pelacakan pesanan, upload bukti transfer, pengajuan retur/RMA dengan bukti foto, buku alamat, verifikasi email, dan penghapusan akun mandiri.
- **Admin `/cpanel`:** Manajemen katalog & stok multi-gudang, fulfillment & cetak label thermal, pindah alokasi gudang, verifikasi transfer manual, manajemen retur/RMA, moderasi ulasan, serta monitor & konfigurator integrasi (Komerce, CSA ERP, dll.).
- **Customer API `/api/v1`:** Autentikasi Sanctum Bearer (masa berlaku 90 hari, dukungan 2FA) untuk aplikasi mobile Expo iOS/Android.

---

## Requirements

- **PHP 8.4** (`composer.lock` mematok `roave/better-reflection` yang mensyaratkan PHP 8.4) + ekstensi: `pdo_sqlite` (dev), `pdo_pgsql` / `pdo_mysql` (prod), `intl`, `gd`, `bcmath`, `zip`, `mbstring`, `exif`
- **Composer 2**
- **Node.js 22+** (sesuai CI; minimum 20+) & npm

---

## Setup Development (Lokal)

### Cara Cepat

```bash
git clone https://github.com/oceanspacedev/oceanmall.git
cd oceanmall
composer run setup
php artisan db:seed
```

> **Alur Branch:** `main` adalah branch default/production. Seluruh pengembangan masuk ke `staging` terlebih dahulu, lalu dirilis ke `main` melalui Pull Request (`staging` → `main`).

### Atau Langkah Manual

```bash
composer install
cp .env.example .env
php artisan key:generate

# Database lokal default: SQLite
touch database/database.sqlite
php artisan migrate
php artisan db:seed
php artisan storage:link

npm install
npm run build
```

### Menjalankan App Lokal

```bash
composer run dev
```

`composer run dev` menjalankan `php artisan serve`, `queue:listen`, `pail` (log viewer), dan Vite HMR secara bersamaan.

- **Storefront:** [http://localhost:8000](http://localhost:8000)
- **Admin Panel:** [http://localhost:8000/cpanel](http://localhost:8000/cpanel)

> **Penting:** Jangan jalankan `php artisan shopper:link` saat memakai `php artisan serve` — symlink `public/cpanel` akan menutupi route admin dan menyebabkan `/cpanel` mengembalikan 404.

### Mobile App (Expo)

```bash
cd mobile
cp .env.example .env
npm install
npm run dev
```

Panduan lengkap mobile ada di [`mobile/README.md`](mobile/README.md) dan [`mobile/TESTING.md`](mobile/TESTING.md).

---

## Integrasi Modular (Plug-and-Play)

Seluruh provider pihak ketiga hidup terisolasi di `app/Integrations/` dan **100% pasif (inert)** sampai API key diisi di `.env`. Tanpa API key apa pun, OceanMall berjalan murni dengan Shopper (pembayaran manual/COD, shipping option per zone, dan input resi manual di `/cpanel`).

| Modul | Kategori | Deskripsi Singkat |
| --- | --- | --- |
| **Komerce** (`app/Integrations/Komerce`) | Payment & Shipping | Payment API (VA & QRIS), QRISLY (opsional), RajaOngkir Cost, Komerce Shipping Delivery |
| **Xendit** (`app/Integrations/Xendit`) | Payment | Xendit Invoice hosted (VA, QRIS, e-Wallet, Kartu Kredit) |
| **Midtrans** (`app/Integrations/Midtrans`) | Payment | Midtrans Snap hosted (VA, QRIS, GoPay, ShopeePay, Kartu Kredit) |
| **Biteship** (`app/Integrations/Biteship`) | Shipping | Pencarian area, tarif, booking + pickup, tracking, cancel |
| **KiriminAja** (`app/Integrations/KiriminAja`) | Shipping | Pencarian kecamatan/kelurahan, tarif, request pickup, tracking, cancel |
| **CSA ERP** (`app/Integrations/Csa`) | ERP (Paralel) | Pencatatan penjualan (`bjual_x`), Sales Order (`bso_x`), pembatalan (`cancel`), retur (`nqjual` minus), & rekonsiliasi manual di `/cpanel/integrations/csa` |

**Aturan utama:**
- Hanya **1 payment provider** (`PAYMENT_PROVIDER`) dan **1 shipping provider** (`SHIPPING_PROVIDER`) yang berjualan sekaligus. Cek dengan `php artisan providers:status`.
- **CSA ERP** bersifat paralel & opsional — berjalan bersama provider pembayaran/pengiriman apa pun begitu `CSA_BASE_URL` dan `CSA_SECRET_KEY` diisi. Cek dengan `php artisan csa:status`.
- **Stripe** mati by default (`PAYMENT_STRIPE_ENABLED=false`).

Detail seluruh env variable, URL webhook, checklist sandbox, dan cara menambah/melepas modul tersedia di **[`docs/integrations.md`](docs/integrations.md)**.

---

## Production & Operasional (Ringkasan)

Konfigurasi production (500+ CCU & multi-node stateless) menggunakan:

- **Laravel Octane (FrankenPHP)** di port `8087` (`npm run start`) di belakang Nginx reverse proxy (`TRUSTED_PROXIES`).
- **PostgreSQL 17+** atau **MySQL 8.4+ / 9.x (InnoDB)** — MySQL otomatis terkunci pada `READ COMMITTED` dengan tabel lock `cart_owner_locks`.
- **Redis** untuk `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION`, dan `APP_MAINTENANCE_DRIVER=cache`.
- **S3 / Cloudflare R2 / MinIO** (`FILESYSTEM_DISK=s3` + `AWS_PRIVATE_BUCKET` yang terpisah), diverifikasi via `php artisan storage:check --write`.
- **Queue worker & Cron scheduler wajib berjalan** di semua instalasi (untuk email verifikasi akun, notifikasi pesanan, fulfillment resi, expire unpaid, prune cart, dan sync CSA):
  - `php artisan queue:work`
  - `* * * * * php artisan schedule:run`
- **Seed production:** `ADMIN_EMAIL=... ADMIN_PASSWORD=... php artisan db:seed --force` (hanya membuat katalog + 1 admin; data demo otomatis ditolak).
- **Staging / host bersama:** akun demo berkata sandi bawaan hanya dibuat bila `APP_URL` host lokal; di host lain admin dibuat dari `ADMIN_EMAIL` / `ADMIN_PASSWORD`. Cek host yang sudah terlanjur di-seed dengan `php artisan accounts:demo-passwords` ([detail](docs/deployment.md#staging-dan-host-bersama-lain-di-luar-production)).

Panduan lengkap konfigurasi `.env`, database, object storage, jadwal Artisan, dan catatan upgrade historis tersedia di **[`docs/deployment.md`](docs/deployment.md)**.

---

## Testing & Quality Checks

> Feature test merender halaman Inertia dan memerlukan Vite manifest — jalankan `npm run build` terlebih dahulu sebelum `composer test` atau `phpunit`.

| Command | Keterangan |
| --- | --- |
| `npm run build && composer test` | Build aset frontend & jalankan seluruh suite PHPUnit (SQLite) |
| `php -d memory_limit=1G vendor/bin/phpunit` | Jalankan PHPUnit langsung dengan alokasi memori 1 GB |
| `vendor/bin/pint --test` | Cek format kode PHP (Laravel Pint) |
| `npm run lint:check` / `npm run lint` | Cek / perbaiki ESLint |
| `npm run types:check` | Cek tipe TypeScript / Vue (`vue-tsc --noEmit`) |
| `npm run format:check` / `npm run format` | Cek / format Prettier di `resources/` |
| `npm run test:js` | Unit test helper JavaScript (`tests/js/*.test.mjs`) |
| `npm run test:e2e` | Playwright E2E desktop (`chromium`) |
| `npm run test:e2e:smoke` | Playwright smoke test (`@smoke`) |
| `npm run test:e2e:mobile` | Playwright mobile viewport (`mobile-chrome`) |
| `npm run test:e2e:a11y` | Audit aksesibilitas Axe (`e2e/a11y.spec.ts`) |
| `npm run qa:http` / `npm run qa:full` | Skrip QA HTTP storefront & regresi penuh |

**CI GitHub Actions** ([`.github/workflows/ci.yml`](.github/workflows/ci.yml)) otomatis menjalankan 4 job pada setiap PR dan push ke `main` / `staging`:
1. `Web` — ESLint, JS unit tests, Vite build, PHPUnit (SQLite)
2. `Web PHPUnit (PostgreSQL 17)`
3. `Web PHPUnit (MySQL 8.4)` — termasuk row-lock concurrency race replays (`OCEANMALL_PG_CONCURRENCY_TEST=1`)
4. `Mobile` — typecheck, Prettier, color tokens, unit tests, & `expo-doctor`

---

## Struktur Direktori

```text
app/
├── Actions/                 # Aksi domain (cart, checkout, order, shipping — provider-neutral)
├── Addons/Store/            # Addon cPanel generik 'oceanmall-store'
├── Console/Commands/        # Command operasional (storage:check, providers:status, shipping:*, orders:*, carts:*)
├── Http/Controllers/        # Storefront web, Customer API (/api/v1), & account controllers
├── Integrations/            # Modul plug-and-play: Komerce, Xendit, Midtrans, Biteship, KiriminAja, Csa
├── Payment/ & Shipping/     # Kontrak driver netral, ActiveProvider, ShippingCapabilities, PaymentActions
config/shopper/              # Konfigurasi Shopper & saklar operator driver
docs/                        # Panduan deployment, integrasi, kontrak resmi API, & QA
e2e/                         # Playwright E2E, mobile, & a11y tests
mobile/                      # Aplikasi mobile Expo (iOS & Android)
patches/                     # Composer patches (IDR zero-decimal, Wayfinder, Shopper fixes)
resources/js/                # Storefront Vue 3 + Inertia + TypeScript
routes/                      # web.php, api.php, console.php
tests/                       # PHPUnit feature/unit tests & JS unit tests
```

---

## Dokumentasi Terkait

- **[`docs/deployment.md`](docs/deployment.md)** — Setup production Octane/FrankenPHP, PostgreSQL & MySQL InnoDB, S3/R2/MinIO, worker/scheduler, dan catatan upgrade rilis.
- **[`docs/integrations.md`](docs/integrations.md)** — Konfigurasi lengkap Komerce, Xendit, Midtrans, Biteship, KiriminAja, CSA ERP, webhook, sandbox checklist, dan panduan tambah provider.
- **[`docs/official-contracts/README.md`](docs/official-contracts/README.md)** — Ringkasan kontrak resmi Komerce (Payment API, QRISLY, Shipping Cost, Shipping Delivery).
- **[`mobile/README.md`](mobile/README.md)** & **[`mobile/TESTING.md`](mobile/TESTING.md)** — Setup & pengujian aplikasi mobile Expo.

---

## Catatan & Lisensi

- **Jangan pernah commit `.env` atau API key/kredensial asli.**
- Lisensi kode aplikasi: **MIT**. Paket Shopper mengikuti lisensi resmi dari [Shopper Labs](https://laravel.shopper.io).
