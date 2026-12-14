# Indeks Kontrak Komerce / RajaOngkir

Folder ini merangkum dokumentasi resmi provider **Komerce & RajaOngkir (Collaborator)** di
https://rajaongkir.com/docs sebagai rujukan teknis untuk integrasi OceanMall.

## Cara membaca

- Setiap file memisahkan tiga hal: **isi dokumentasi resmi**, **hal yang tidak didefinisikan
  dokumentasi resmi**, dan **catatan atau pengamatan OceanMall**. Hanya bagian pertama yang
  berstatus kontrak.
- Nama field ditulis persis seperti di dokumentasi resmi. Nilai contoh bersifat ilustrasi.
- Halaman resmi di beberapa tempat saling bertentangan. Tiap file punya bagian "Where the official
  pages disagree" yang mencatatnya, beserta bacaan yang diikuti OceanMall.
- Kalau isi file ini berbeda dari halaman resmi, **halaman resmi yang benar**. Periksa ulang
  halaman resminya sebelum mengubah perilaku integrasi, lalu perbarui file ini dan tanggalnya.

## Status verifikasi

Situs dokumentasi resmi berisi 55 halaman. Semuanya dibaca pada 14 Desember 2026.

| Kontrak | Terakhir dicocokkan | Halaman resmi |
|---|---|---|
| [Shipping Cost API V2](shipping-cost-v2.md) | 14 Desember 2026 | 17 halaman `shipping-cost/…` |
| [Shipping Delivery API V1](shipping-delivery-v1.md) | 14 Desember 2026 | 17 halaman `delivery-order-api/…` dan lembar UAT resmi |
| [Payment API V1](payment-api-v1.md) | 14 Desember 2026 | 7 halaman `payment-api/getting-started/…` |
| [QRISLY API V1](qrisly-v1.md) | 14 Desember 2026 | 8 halaman `qrisly/getting-started/…` |

Enam halaman sisanya ada di bagian Introduction dan dirangkum di bawah.

Indeks ini sebelum 14 Desember 2026 menyebut keempat file sebagai salinan lengkap dokumentasi
resmi, padahal file-file itu memuat hal yang tidak ada di sana. Contohnya: endpoint cancel payment, contoh
payload callback Payment, `pickup_time` berformat `HH:MM:SS`, field respons status QRISLY yang
keliru, dan nama field webhook QRISLY yang keliru. Hal-hal itu sudah dikoreksi atau dipindah ke
bagian "Not defined by the official pages" pada masing-masing file.

## Yang berlaku untuk semua produk (bagian Introduction)

Sumber: halaman muka https://rajaongkir.com/docs dan halaman di bawah
`https://rajaongkir.com/docs/introduction/`.

- **Paket.** Akun baru otomatis berpaket Starter (`register`).
- **Shipping Cost** langsung bisa dipakai dengan akun Starter, tanpa pengajuan dokumen. Produk ini
  selalu live: tombol Sandbox/Live di dashboard tidak memengaruhinya.
- **Payment dan QRIS** dimulai di mode Sandbox. Mode Live baru terbuka setelah pengajuan dokumen
  ("document request"). Halaman resmi tidak merinci isi pengajuan itu.
- **Shipping Delivery** butuh paket Enterprise. Key-nya tidak muncul sebelum paket dinaikkan dari
  menu Billings.
- **UAT.** Halaman `reference/how-to-input-uat` menaut ke lembar UAT resmi. Isinya 21 kasus,
  semuanya Shipping Delivery; rangkumannya ada di [shipping-delivery-v1.md](shipping-delivery-v1.md).
  `php artisan komerce:uat` adalah laporan kesiapan milik OceanMall, bukan lembar UAT tersebut.
- **Check Balance API** (`reference/check-balance`): `GET
  https://api.collaborator.komerce.id/user/api/v1/wallet/balance` dengan header `X-Api-Key`,
  mengembalikan `data.balance`, `data.currency`, `data.status`, `data.updated_at`. Contoh galatnya
  menyebut batas 60 permintaan per menit. OceanMall tidak memanggil endpoint ini.
- **System Update Log** (`system-update-log`): kosong saat dicek.
- **Plugin WooCommerce** (`reference/rajaongkir-plugin`): tidak dipakai OceanMall.

---

## Daftar kontrak

1. **[Shipping Cost API V2](shipping-cost-v2.md)**
   - Base URL: `https://rajaongkir.komerce.id/api/v1/` (hanya live)
   - Key: header `key: <SHIPPING_COST_KEY>`
   - Cakupan: Search Domestic Destination (`GET`), Search International Destination (`GET`),
     Calculate Domestic Cost (`POST`), Calculate International Cost (`POST`), Tracking AWB
     (`POST track/waybill`), metode Step-by-Step (province, city, district, sub-district, dan
     `POST calculate/district/domestic-cost`), serta tabel kurir resmi.

2. **[Shipping Delivery API V1](shipping-delivery-v1.md)**
   - Base URL: `https://api.collaborator.komerce.id/` (production) /
     `https://api-sandbox.collaborator.komerce.id/` (sandbox)
   - Key: header `x-api-key: <SHIPPING_DELIVERY_KEY>`
   - Cakupan: Search Destination (`GET`), Calculate (`GET`), Store Order (`POST`), Detail Order
     (`GET`), Cancel Order (`PUT`), Pickup Order (`POST`), Label Order (`POST`), History AWB
     (`GET`), Webhook (`PUT` ke URL merchant), aturan asuransi, dan lembar UAT resmi.

3. **[Payment API V1](payment-api-v1.md)**
   - Base URL: `https://api.collaborator.komerce.id/user` (production) /
     `https://api-sandbox.collaborator.komerce.id/user` (sandbox)
   - Key: header `x-api-key: <PAYMENT_KEY>`
   - Cakupan: Payment Methods (`GET`), Create Payment VA dan QRIS (`POST`), Payment Status
     (`GET`), Callback dengan signature HMAC-SHA256 di header `X-Callback-Api-Key`.
   - Dokumentasi resmi **tidak** memuat endpoint cancel payment.

4. **[QRISLY API V1](qrisly-v1.md)**
   - Base URL: `https://api.collaborator.komerce.id/user` (production) /
     `https://api-sandbox.collaborator.komerce.id/user` (sandbox)
   - Key: header `X-API-Key: <QRISLY_KEY>`
   - Cakupan: Upload QRIS (`POST`), Generate QRIS (`POST`), Check Payment Status (`GET`), Webhook
     (`payment.success` / `payment.expired`), dan aplikasi listener Android.
   - Pada run sandbox 11 Desember 2026 QRISLY tidak dijalankan (tidak ada QRIS id), jadi belum ada
     bukti di repo bahwa pemanggilan QRISLY OceanMall cocok dengan layanan aslinya.

---

## Dokumen terkait

- Rencana historis per 12 Agustus 2026 (bagian `API-PY-004` dan `CON-014` masih mengasumsikan cancel Payment dan status `CANCELED` yang belum dikonfirmasi) — [komerce-rajaongkir-goal-loop.md](../chain-of-truth/komerce-rajaongkir-goal-loop.md)
- Bukti run sandbox 11 Desember 2026: [komerce-coverage.md](../production-readiness/lanes/l1/komerce-coverage.md)
