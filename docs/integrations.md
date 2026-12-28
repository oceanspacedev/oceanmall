# Panduan Integrasi Provider & ERP (Plug-and-Play)

OceanMall dibangun dengan prinsip **Shopper-first**: checkout, order, dan `/cpanel` memakai kontrak generik, sementara seluruh provider pembayaran, pengiriman, dan ERP hidup sebagai modul terisolasi di `app/Integrations/<Nama>/` dan didaftarkan di [`bootstrap/providers.php`](../bootstrap/providers.php).

Kode generik tidak pernah mengimpor modul mana pun, dan antar-modul tidak saling mengimpor (dijaga otomatis oleh `tests/Feature/Modules/ModuleBoundaryTest.php` dan `StoreWithoutKomerceModuleTest.php`).

---

## 1. Daftar Modul Tersedia

| Modul | Lokasi | Jenis | Fungsi Utama |
| --- | --- | --- | --- |
| **Komerce** | `app/Integrations/Komerce` | Payment + Shipping | Payment API (VA & QRIS), QRISLY (opsional), RajaOngkir Shipping Cost, Komerce Shipping Delivery |
| **Xendit** | `app/Integrations/Xendit` | Payment | Xendit Invoice hosted (VA, QRIS, e-Wallet, Kartu Kredit) |
| **Midtrans** | `app/Integrations/Midtrans` | Payment | Midtrans Snap hosted (VA, QRIS, GoPay, ShopeePay, Kartu Kredit) |
| **Biteship** | `app/Integrations/Biteship` | Shipping | Pencarian area, tarif kurir, booking order + pickup, tracking, cancel |
| **KiriminAja** | `app/Integrations/KiriminAja` | Shipping | Pencarian kecamatan/kelurahan, tarif, request pickup, tracking, cancel |
| **CSA ERP** | `app/Integrations/Csa` | ERP (Paralel) | Sinkronisasi penjualan (`bjual_x`), Sales Order (`bso_x`), pembatalan (`cancel`), retur (`nqjual` minus), & rekonsiliasi manual |
| **Stripe** | `shopper/stripe` | Payment (bawaan) | **Nonaktif by default** (`PAYMENT_STRIPE_ENABLED=false`) |

---

## 2. Aturan Ganti Provider & Mode Keyless

Semua modul tetap aman terdaftar di `bootstrap/providers.php`, namun **100% pasif (inert)** sampai kredensialnya diisi di `.env` (`isConfigured()`).

### Aturan Satu Provider Aktif per Jenis

Walaupun beberapa modul memiliki API key, toko hanya menjual melalui **satu payment provider** dan **satu shipping provider** pada satu waktu (`App\Support\ActiveProvider`). Pembayaran dan pengiriman dipilih terpisah (mis. Komerce Payment + Biteship diperbolehkan; Komerce Payment + Xendit bersamaan tidak). **CSA ERP** bersifat paralel/independen dan berjalan bersama payment/shipping provider mana pun.

```env
# Pilih eksplisit jika lebih dari satu provider memiliki key:
PAYMENT_PROVIDER=komerce      # komerce | xendit | midtrans | none
SHIPPING_PROVIDER=komerce     # komerce | biteship | kiriminaja | none
```

Cek provider yang aktif saat ini:

```bash
php artisan providers:status
```

| Kebutuhan | Cara |
| --- | --- |
| **Aktifkan provider** | Isi API key di `.env` → `php artisan config:clear` → seed metode bayar/kurir (`PaymentMethodSeeder`, `CarrierSeeder`, `ZoneSeeder`) atau `php artisan shipping:sync-carriers` → daftarkan webhook. |
| **Matikan sementara (key tetap)** | Set `PAYMENT_<X>_ENABLED=false` atau `SHIPPING_<X>_ENABLED=false`. Webhook pembayaran tetap diproses selama key ada agar invoice yang sudah terbit masih bisa melunasi order. |
| **Pindah shipping provider** | Ubah `SHIPPING_PROVIDER`, jalankan `php artisan shipping:sync-carriers`, dan isi origin gudang di `/cpanel` → Settings → Locations. Order yang sudah dibuat di provider lama tetap diselesaikan oleh provider lama selama key-nya belum dihapus. |
| **Lepas modul total** | Hapus baris provider di `bootstrap/providers.php`, hapus `app/Integrations/<Nama>`, `tests/Feature/<Nama>`, `tests/Unit/<Nama>`, lalu jalankan `composer dump-autoload`. |

### Mode Tanpa Provider (Keyless / Pure Shopper)

Kosongkan semua API key (atau set `PAYMENT_PROVIDER=none`, `SHIPPING_PROVIDER=none`):

- **Pembayaran:** Metode manual (`driver=manual`, mis. COD / transfer bank dengan upload bukti & verifikasi staf).
- **Ongkir:** Carrier Shopper + shipping option per zone (`/cpanel` → Settings → Zones / Carriers).
- **Alamat:** Kota/provinsi/kode pos diketik bebas tanpa autocomplete district eksternal.
- **Resi & Tracking:** AWB dan event pengiriman diisi manual oleh staf di `/cpanel/orders/{id}/detail`.
- **Webhook & Jadwal:** Endpoint webhook menjawab `200 {status: disabled}` dan cron provider tidak mengeksekusi pekerjaan apa pun.

---

## 3. Ringkasan Endpoint Webhook

Semua webhook hanya diperlakukan sebagai **sinyal**: status dan nominal selalu diverifikasi ulang langsung ke API provider sebelum mengubah order/shipment (`MarkOrderPaid`). Seluruh route di bawah `/webhooks/*` sudah bebas CSRF.

| Modul | Method & URL | Verifikasi & Tempat Pendaftaran |
| --- | --- | --- |
| **Komerce Payment** | `POST {APP_URL}/webhooks/komerce/payment` | HMAC-SHA256 `X-Callback-Api-Key` (`KOMERCE_WEBHOOK_SECRET`, default turunan `APP_KEY`). URL dikirim otomatis per order via `callback_url`. |
| **Komerce Delivery** | `PUT` / `POST {APP_URL}/webhooks/komerce/delivery` | Daftarkan di Collaborator → Developer → Webhook Shipping Delivery. |
| **Komerce QRISLY** | `POST {APP_URL}/webhooks/komerce/qrisly` | Hanya bila `KOMERCE_QRISLY_API_KEY` + `KOMERCE_QRISLY_QRIS_ID` aktif. |
| **Xendit** | `POST {APP_URL}/webhooks/xendit/invoice` | Header `x-callback-token` (`XENDIT_CALLBACK_TOKEN`). Dashboard → Settings → Webhooks → Invoices (centang juga invoice expired). |
| **Midtrans** | `POST {APP_URL}/webhooks/midtrans/notification` | Verifikasi `signature_key` memakai `MIDTRANS_SERVER_KEY`. Dashboard → Settings → Payment → Notification URL. |
| **Biteship** | `POST {APP_URL}/webhooks/biteship` | Header `X-Biteship-Secret` (`BITESHIP_WEBHOOK_SECRET`). Dashboard → Integrations → Webhook (`order.status`, `order.waybill_id`, `order.price`). |
| **KiriminAja** | `POST {APP_URL}/webhooks/kiriminaja` | Daftarkan via `php artisan kiriminaja:set-callback` (opsional `?token=KIRIMINAJA_WEBHOOK_SECRET`). |

---

## 4. Konfigurasi per Modul

### A. Komerce (Payment API, QRISLY, RajaOngkir Cost, Shipping Delivery)

Kontrak resmi provider terdokumentasi di [`docs/official-contracts/README.md`](official-contracts/README.md).

| Variable | Keterangan |
| --- | --- |
| `KOMERCE_SANDBOX` | Opsional. Default otomatis `true` di luar production, `false` saat `APP_ENV=production`. |
| `KOMERCE_SHIPPING_COST_API_KEY` | Key **Shipping Cost** dari [collaborator.komerce.id/settings](https://collaborator.komerce.id/settings). |
| `KOMERCE_SHIPPING_DELIVERY_API_KEY` | Key **Shipping Delivery** (booking AWB, label, tracking). |
| `KOMERCE_PAYMENT_API_KEY` | Key **Payment API** (VA & QRIS). |
| `KOMERCE_ENABLED` | Kosong = auto-detect per produk; `false` = matikan seluruh modul walau key ada. |
| `KOMERCE_WEBHOOK_SECRET` | Opsional; jika kosong otomatis diturunkan dari `APP_KEY`. |
| `KOMERCE_PICKUP_VEHICLE` / `KOMERCE_PICKUP_TIME` | Default `Motor` dan `10:00` (`HH:mm`). |
| `KOMERCE_QRISLY_API_KEY` / `KOMERCE_QRISLY_QRIS_ID` | Opsional. Jika kosong, QRIS otomatis lewat Payment API. Baca [`qrisly-v1.md`](official-contracts/qrisly-v1.md) sebelum mengaktifkan. |
| `KOMERCE_TIMEOUT` | Timeout HTTP client (detik, default 30). Dari halaman toko, panggilan yang hanya membaca (ongkir, wilayah, status, tracking) dibatasi `PROVIDER_READ_SECONDS` (default 10). |
| `PAYMENT_KOMERCE_ENABLED` | Saklar operator driver payment `komerce` (default `true`). |
| `RAJAONGKIR_COURIERS` | Override manual kurir (default kosong: ambil dari `shipping:sync-carriers`). |
| `KOMERCE_PAYMENT_BASE_URL` / `RAJAONGKIR_DELIVERY_BASE_URL` / `RAJAONGKIR_COST_BASE_URL` | Override opsional; host sandbox/live dipilih otomatis dari `KOMERCE_SANDBOX`. |

**Checklist cepat sandbox Komerce:**

1. Isi key Komerce di `.env` (biarkan base URL dikomentari agar otomatis sandbox) dan `PAYMENT_STRIPE_ENABLED=false`.
2. Jalankan `php artisan migrate`, `php artisan komerce:capabilities`, `php artisan db:seed --class=PaymentMethodSeeder`, dan `php artisan shipping:sync-carriers`.
3. Di `/cpanel` → Settings → Locations, set origin RajaOngkir pada gudang default.
4. Jalankan queue worker (`composer run dev`) + scheduler (`php artisan schedule:work`).
5. Uji simulasi bayar lokal bila perlu: `php artisan komerce:simulate-payment ORD-...` (hanya env lokal + sandbox), atau jalankan UAT otomatis:
   - `php scripts/live-customer-qris-e2e-uat.php`
   - `php scripts/live-warehouse-ops-e2e-uat.php`
   - `php artisan komerce:uat`

---

### B. Xendit

Metode bayar: `xendit-qris`, `xendit-va-{bca,bni,bri,mandiri,permata}`, `xendit-{ovo,dana,shopeepay,linkaja}`, `xendit-credit-card` (kartu kredit nonaktif default). Pastikan pembebanan biaya ke pembeli di dashboard Xendit **dimatikan** agar `paid_amount` cocok persis dengan total pesanan.

| Variable | Keterangan |
| --- | --- |
| `XENDIT_SECRET_KEY` | `xnd_development_` (test) atau `xnd_production_` (live). Key test ditolak di production kecuali `XENDIT_ALLOW_DEVELOPMENT_KEY_IN_PRODUCTION=true`. |
| `XENDIT_CALLBACK_TOKEN` | Token verifikasi header `x-callback-token`. |
| `XENDIT_INVOICE_DURATION` | Masa berlaku invoice dalam detik (default `86400`). |
| `XENDIT_SUCCESS_REDIRECT_URL` / `XENDIT_FAILURE_REDIRECT_URL` | Opsional; default halaman order pelanggan (`{order}` diganti kode acak order, `sh_orders.public_id`). |
| `XENDIT_TIMEOUT` | Timeout HTTP (detik, default `15`). |

---

### C. Midtrans

Metode bayar: `midtrans-qris`, `-gopay`, `-shopeepay`, `-bca-va`, `-bni-va`, `-bri-va`, `-mandiri-bill`, `-permata-va`, `-other-va`, `-credit-card`. Percobaan bayar ulang memakai order id `{nomor}~{n}`.

| Variable | Keterangan |
| --- | --- |
| `MIDTRANS_SERVER_KEY` | Server key Midtrans. |
| `MIDTRANS_CLIENT_KEY` | Opsional (tidak diperlukan alur redirect Snap). |
| `MIDTRANS_IS_PRODUCTION` | **Wajib `true` di production**; key `SB-` dengan `true` otomatis ditolak. |
| `MIDTRANS_EXPIRY_MINUTES` | Umur transaksi Snap (default `1440`, maks 7 hari). |
| `MIDTRANS_FINISH_URL` / `MIDTRANS_TIMEOUT` | Opsional (default halaman order / `30` detik). |

---

### D. Biteship

Tarif (`POST /v1/rates/couriers`, cached), booking (`POST /v1/orders` setelah order lunas), tracking, cancel. Label memakai label thermal bawaan `/cpanel`. Kurir instan & COD belum didukung.

| Variable | Keterangan |
| --- | --- |
| `BITESHIP_API_KEY` | `biteship_test.` / `biteship_live.` (key test ditolak di production; key live ditolak di `local`/`testing`). |
| `BITESHIP_WEBHOOK_SECRET` | Secret buatan sendiri (wajib; kosong = webhook ditolak 401). |
| `BITESHIP_DELIVERY_TYPE` / `BITESHIP_PICKUP_TIME` | `now` atau `scheduled` + jam WIB `HH:mm`. |
| `BITESHIP_RATE_CACHE_HOURS` | Default `12` (`0` = tanpa cache). |
| `BITESHIP_ITEM_CATEGORY` / `BITESHIP_TIMEOUT` / `BITESHIP_BASE_URL` | Opsional. |

---

### E. KiriminAja

Id tujuan `{kecamatan}:{kelurahan}`, tarif cached, `request_pickup` setelah lunas, tracking, cancel sebelum pickup. COD tidak didukung; gunakan akun KA Credit / Term of Payment untuk AWB otomatis.

| Variable | Keterangan |
| --- | --- |
| `KIRIMINAJA_API_KEY` | Bearer key dari dashboard KiriminAja. |
| `KIRIMINAJA_BASE_URL` | Default sandbox `https://tdev.kiriminaja.com`. **Production wajib diisi** `https://client.kiriminaja.com`. |
| `KIRIMINAJA_WEBHOOK_SECRET` | Opsional (`?token=` pada URL callback). |
| `KIRIMINAJA_PICKUP_SCHEDULE` / `KIRIMINAJA_DROP_OFF` | `auto` atau `HH:MM` WIB; `true` untuk drop-off counter. |
| `KIRIMINAJA_INSURANCE` / `KIRIMINAJA_SYNC_WHITELIST` | Opsional. |
| `KIRIMINAJA_REQUEST_PICKUP_PATH` | Default `api/mitra/v6.1/request_pickup`. |

---

### F. CSA ERP (`app/Integrations/Csa`)

Integrasi ERP internal **Complete Group (CSA Core API v2026-01-22)** yang berjalan paralel dengan payment/shipping provider mana pun. Tetap 100% inert (termasuk menyembunyikan kartu CSA di detail pesanan) selama `CSA_BASE_URL` dan `CSA_SECRET_KEY` kosong.

**Kapabilitas utama:**
- **Direct Sales (`bjual_x`)** dan **Sales Order (`bso_x`)** — `action: add` & `action: cancel` dengan idempotency outbox (`csa_sync_records`) dan per-order `Cache::lock`.
- **Retur penjualan (`bjual_x` dengan `nqjual` minus)** per RMA (`document_kind = "rma-{id}"`) dari kartu detail pesanan, mendukung retur parsial & pembatalan dokumen retur.
- **Trigger fleksibel:** `on_paid` (default), `on_completed`, `on_created` (khusus `bso_x` untuk COD/belum lunas), atau `manual`.
- **Kepatuhan payload ketat:** harga & diskon baris selalu tax-inclusive (termasuk gross-up otomatis untuk order tax-exclusive), validasi fail-fast Master Reason (`creason`/`creason2`), aturan `cuom` (`bjual_x` wajib, `bso_x` opsional), deteksi & peringatan split multi-gudang (`Split WH:` di `foot3`), dan pemulihan otomatis record `processing` stale (> 120 detik).
- **UI cPanel di `/cpanel/integrations/csa`:** konfigurasi mapping bank (`cbnkid`), gudang (`cwhseid`), kode reason, warning kesiapan otomatis, antrean sync, retry, cancel, dan **Rekonsiliasi Manual** untuk kasus timeout-after-commit.

| Variable | Default | Keterangan |
| --- | --- | --- |
| `CSA_BASE_URL` | *(kosong)* | Base URL CSA Core API (mis. `https://csa.example.com/api`). |
| `CSA_SECRET_KEY` | *(kosong)* | Header `secretkey` autentikasi & konteks site/customer CSA. |
| `CSA_ENABLED` | *(auto)* | Kosong = aktif otomatis bila URL + key terisi; `false` = paksa nonaktif. |
| `CSA_API_TYPE` | `bjual_x` | `bjual_x` (penjualan langsung) atau `bso_x` (sales order). Dapat diatur dari `/cpanel/integrations/csa`. |
| `CSA_TRIGGER` | `on_paid` | `on_paid`, `on_completed`, `on_created` (khusus `bso_x`), atau `manual`. |
| `CSA_AUTO_CANCEL` | `true` | Otomatis kirim `action: cancel` saat order dibatalkan. |
| `CSA_REQUIRE_REASON_CODE` | `true` | Fail-fast sebelum kirim bila `nadj`/`nadj2 != 0` tanpa kode `creason`/`creason2` terpetakan. |
| `CSA_BSO_CANCEL_PO_FIELD` | `custpo` | Field nomor PO saat cancel `bso_x` (`custpo` sesuai PDF hal. 10; ubah ke `ccustpo` jika server memakai nama hal. 7). |
| `CSA_DEFAULT_UOM` | `PCS` | Wajib diisi untuk `bjual_x`; boleh kosong untuk `bso_x` agar mengikuti Master Item CSA. |
| `CSA_PPN_PERCENT` | *(kosong)* | Kosong = ikuti Parameter Khusus PPN CSA (`bjual_x`) / tarif pajak aktual order (`bso_x`, `0` bila non-PPN). |
| `CSA_TIMEOUT` | `30` | Timeout HTTP client (detik). |

**Diagnostik & checklist live UAT CSA:**
1. Isi `CSA_BASE_URL` dan `CSA_SECRET_KEY` di `.env`, lalu atur mapping `cbnkid` (Master Bank), `cwhseid` (Gudang), dan `creason`/`creason2` (Master Reason) di `/cpanel/integrations/csa`.
2. Jalankan `php artisan csa:status` dan pastikan 0 peringatan kesiapan (bank, reason, UOM, SKU).
3. Lakukan 1× uji kirim nyata di staging (`add` → verifikasi nomor `cconum`/`csonum` → `cancel`), termasuk cek apakah server CSA butuh `CSA_BSO_CANCEL_PO_FIELD=ccustpo`. `namount` (dan `namtchg`) selalu dikirim sebagai angka JSON, bukan string: tim CSA mengonfirmasi tipe `namount` numeric (contoh ber-tanda-kutip di PDF hal. 4 & 8 tidak diikuti).

---

## 5. Panduan Developer: Menambah Provider Pembayaran / Pengiriman Baru

Seluruh perubahan cukup diletakkan di modul baru tanpa menyentuh checkout, order, atau cPanel generik:

1. **Buat modul** di `app/Integrations/<Provider>/` dengan ServiceProvider sendiri dan daftarkan di [`bootstrap/providers.php`](../bootstrap/providers.php). Jadikan `KomerceServiceProvider` atau `XenditServiceProvider` sebagai referensi.
2. **Implementasikan driver Shopper:** `Shopper\Payment\Contracts\PaymentDriver` atau `Shopper\Shipping\Contracts\ShippingDriver` (`isConfigured()` wajib jujur).
3. **Implementasikan kontrak app yang relevan saja** (kode generik mengecek via `instanceof`):
   - `app/Shipping/Contracts`: `ResolvesDestinations`, `RequiresDestination`, `RequiresOriginId`, `ValidatesOriginIds`, `RequiresCoordinates`, `FulfillsShipments`, `PrintsLabels`, `CancelsShipments`, `ReconcilesShipments`, `TracksShipments`, `SyncsCarriers`, `DelegatesQuotes`, `DelegatesFulfillment`, `PresentsCarriers`, `NormalizesSelectedRates`.
   - `app/Payment/Contracts`: `ProvidesPaymentAction`, `ProvidesPaymentCatalog`, `ReconcilesPayments`, `RetriesPayments`, `ExpiresPayments`, `ConfirmsBeforeOrder`.
4. **Daftarkan driver & saklar operator:** `Payment::extend('<code>', ...)` / `Shipping::extend('<code>', ...)` dengan config modul via `mergeConfigFrom()`, plus `'<code>' => ['enabled' => ...]` di `config/shopper/{payment,shipping}.php` (entry tanpa `enabled` dianggap mati).
5. **Seed & logo:** kaitkan lewat `PaymentMethodSeeder::extend()`, `CarrierSeeder::extend()`, `CarrierLogos::extend()`, dan `PaymentLogos::extend()`.
6. **Data shipment & events netral:** simpan referensi provider di `order_shipments.external_reference`, timeline di `metadata.tracking_history` (`App\Shipping\ShipmentMetadata`), konfirmasi pelunasan selalu lewat `App\Actions\Orders\MarkOrderPaid`, dan normalisasi status tracking lewat `NormalizeShipmentStatus`.
7. **Tests:** taruh test khusus modul di `tests/Feature/<Provider>/` dan `tests/Unit/<Provider>/`. Test generik yang menyentuh modul wajib memanggil `$this->requireModules('<Provider>')` agar tetap lulus bila modul dilepas (`ModuleBoundaryTest`).
