# Laporan kesiapan produksi OceanMall

Laporan akhir, 2026-12-12. Branch `qa/production-readiness` (hub), berbasis `origin/staging` `de63c69`.
Laporan sementara sebelumnya ada di riwayat git file ini.

## Keputusan

**CONDITIONAL GO untuk Web (storefront dan `/cpanel`). NO-GO untuk build toko Android.**

Kode di `qa/production-readiness` layak dirilis: semua perbaikan sudah direview model dari vendor
lain, suite hijau di SQLite dan PostgreSQL, dan tidak ada defect high atau critical yang terbuka di
kode tanpa jalan keluar. Tetapi Web baru boleh live setelah syarat di bawah dipenuhi. Sebagian besar
syarat itu konfigurasi produksi dan keputusan bisnis, bukan kode.

Android belum bisa dikirim ke Play Store: host produksi, kontak dukungan, upload key, proyek EAS dan
akun layanan Play belum ada (D-L4-001). Aplikasinya sendiri lulus 28 dari 28 skenario di emulator.

### Syarat sebelum Web live

Wajib (tanpa ini pembayaran atau keamanan tidak benar):

1. **Gabungkan branch ini ke `staging` lewat PR dan biarkan CI hijau.** Semua perbaikan hanya ada di
   sini. Head `staging` sendiri CI-nya merah (D-001). Belum ada yang di-push.
2. **Webhook Komerce.** Isi `KOMERCE_WEBHOOK_SECRET` di produksi dan daftarkan URL webhook HTTPS
   publik di Collaborator. Tanpa itu order lunas tidak pernah tercatat lunas.
3. **Ganti password database produksi** bila sama dengan contoh yang pernah ada di README
   (D-L5-8, masih ada di riwayat git).
4. **Jalankan queue worker dan scheduler**, dan saat deploy ganti HTTP worker dan queue worker
   bersamaan (cache key CSA berubah).
5. **Backup database dan monitoring error.** Belum ada sama sekali (D-L7-010). Minimal backup harian
   PostgreSQL dan satu alat pelapor error sebelum menerima uang asli.
6. **QRISLY tetap mati.** Model TLA+ masih menemukan satu pelanggaran: refund saat QR pengganti
   dibuat membuat QR kedua terbuka di Komerce (D-L6-04). QRIS lewat Payment API tidak terpengaruh.
7. **Satu staf saja yang menyelesaikan sengketa pembayaran** sampai penyelesaiannya dibuat atomik.
   Dua staf yang menekan "Catat Refund Sengketa" bersamaan pada sengketa yang sama bisa membukukan
   refund dua kali: pemeriksaan "sengketa masih terbuka" ada di luar kunci order dan baris sengketa
   tidak dikunci. Ini sudah ada sebelum run ini (temuan review Grok, `reviews/dispute-null-w3.md`).

Keputusan bisnis yang harus diambil:

8. **2FA staf (D-L3-009).** Reset secret 2FA toko yang sudah ada atau tambahkan tanggal konfirmasi,
   keluarkan semua sesi saat deploy, dan apakah QR ditampilkan lagi setelah sesi hilang. Ini tidak
   cukup dengan konfigurasi: tanggal konfirmasi yang tersimpan atau pemutusan sesi seluruh akun butuh
   kode baru (patch pendaftaran 2FA staf diparkir di `proposal/staff-2fa-enrolment` setelah tiga
   review menolak). Reset secret dan keluarkan sesi saat deploy bisa dilakukan tanpa kode baru.
9. **Stok saat order lunas dibatalkan setelah booking (D-L1-007).** Stok tetap tertahan sekarang.
10. **Jendela retur (D-L2-006).** Catatan staf membuka lagi jendela retur yang sudah lewat. Tentukan
   titik mulai dan lamanya (kode 7 hari, teks legal 2x24 jam).
11. **PPN atas ongkir (D-L1-004).** Laporan PPN 37.301, order dan faktur 36.210.

Sisanya ada di "Keputusan pemilik yang masih terbuka". Itu tidak memblokir peluncuran, tetapi tim
keuangan harus tahu perilakunya.

## Bukti utama

| Pemeriksaan | Hasil | Lokasi |
|---|---|---|
| PHPUnit SQLite, hub `b087871` | 1652/1652 | `integration-runs/hub-b087871-phpunit-sqlite.txt` |
| PHPUnit PostgreSQL 17, hub `b087871` | 1651 lulus, 1 dilewati (tes khusus SQLite) | `integration-runs/hub-b087871-phpunit-postgresql.txt` |
| ESLint, hub `b087871` | bersih | `integration-runs/hub-b087871-lint.txt` |
| Suite storefront Playwright di server mirip produksi (:8180, PostgreSQL, Redis) | 24/24 di `47ecf04`, sebelum perbaikan login dan sengketa; tidak diulang di `b087871` | `integration/final/step4-final-head-rerun.txt` |
| Order sandbox Komerce dengan kupon, rekonsiliasi uang, stok, kupon | 2/2 order, 0 pelanggaran (database uji tanpa zona pajak provinsi; dengan zona provinsi, pesanan berpengiriman dilaporkan ambigu, bukan terbukti benar) | `integration/final/step2-*.txt`, `integration/final-fixes/round-3/reconcile-candidate.txt` |
| 2FA staf dengan pengaturan produksi | lulus di `47ecf04`; perubahan login `/cpanel` sesudahnya hanya dites di PHPUnit | `integration/final/step3-staff-2fa.txt` |
| Model TLA+ order dan pembayaran | 12/12 aturan untuk Payment API dan transfer manual; 18/18 mutan tertangkap; QRISLY 1 pelanggaran | skill `verify-order-payment-races` |
| Android di emulator | 28/28 skenario menurut lane; hub memutar ulang 2 alur Maestro, 1 gagal di langkah `hideKeyboard` (masalah harness) | `lanes/l4/` |

Kode hub identik dengan kandidat yang direview (`git diff qa/candidate HEAD -- . ':!docs'` kosong).

Batas bukti: webhook Komerce asli tidak pernah teramati (laptop tidak bisa dijangkau Komerce);
pelunasan diuji dengan request bertanda tangan lokal dan `komerce:simulate-payment`. Order kecil asli
di checklist go-live harus menunjukkan callback Komerce yang menandai order lunas tanpa simulasi, dan
jalur AWB manual paket Starter.

## Hasil skenario

189 skenario dari 8 lane, dikumpulkan dengan `scripts/qa/collect.py`. Daftar lengkap ada di
[`scenarios.tsv`](scenarios.tsv).

| Lane | Cakupan | PASS | FAIL | BLOCKED |
|---|---|---|---|---|
| L1 | Prabayar: VA, QRIS, booking kurir, tracking, batal, refund | 27 | 3 | 2 |
| L2 | COD, transfer manual, retur, refund, keuangan | 17 | 1 | 2 |
| L3 | Katalog, inventori, promo, pajak, pengaturan, role, pelanggan | 32 | 0 | 0 |
| L4 | Android di emulator, kesesuaian dengan Web | 28 | 0 | 0 |
| L5A | Dependency | 3 | 0 | 0 |
| L5B | Otorisasi, batas akses, kontrak API | 37 | 1 | 1 |
| L6 | Uang, stok, konkurensi, verifikasi formal | 16 | 2 | 0 |
| L7 | PostgreSQL, Octane, cache config, seed, scheduler | 15 | 1 | 1 |
| **Total** | | **175** | **8** | **6** |

Tidak ada lagi skenario NOT TESTED. Semua FAIL dan BLOCKED yang tersisa menunggu keputusan pemilik
atau terhalang sandbox, bukan bug kode yang belum diperbaiki:

| Skenario | Status | Sebab |
|---|---|---|
| L1-014, L1-017 | FAIL | PPN atas ongkir (D-L1-004), keputusan pajak |
| L1-020 | FAIL | stok tertahan setelah Komerce membatalkan kiriman (D-L1-007) |
| L2-019 | FAIL | jendela retur dibuka lagi oleh catatan staf (D-L2-006) |
| L5-39 | FAIL | password DB contoh di riwayat git (D-L5-8), ganti password |
| L6-11, L6-14 | FAIL | QRISLY: QR kedua terbuka di Komerce saat refund (D-L6-04), QRISLY tetap mati |
| L7-014 | FAIL | README bagian boot produksi kurang lengkap (D-L7-011) |
| L1-011 | BLOCKED | sandbox tracking menolak AWB-nya sendiri |
| L1-016 | BLOCKED | BNI VA menjawab 500 di sandbox, 9 bank lain lulus |
| L2-003, L2-005 | BLOCKED | sandbox tidak mengeluarkan AWB COD, pickup "failed" tanpa alasan |
| L5-16 | BLOCKED | QRISLY belum punya QRIS id (gambar QRIS toko belum di-upload) |
| L7-012 | BLOCKED | jadwal Shipping Cost non-sandbox tidak dijalankan ulang |

## Yang ditemukan dan diperbaiki di putaran akhir

Verifikasi akhir di server mirip produksi menemukan tiga defect. Semuanya diperbaiki, lalu direview
model dari vendor lain sampai diterima.

- **D-FV-002 (high, akses akun).** Pelanggan yang disuspend atau dianonimkan di `/cpanel` tetap login
  di web, karena sesi hanya dihapus bila disimpan di database, sedangkan produksi memakai Redis.
  Perbaikan lima putaran (review Astra tiap putaran) juga menutup: token API baru untuk akun yang
  dicabut, keranjang lama yang masih bisa dibaca sesi lama, tantangan 2FA yang masih bisa
  diselesaikan, dan login `/cpanel` yang sempat menjalankan event login (dan menggabung keranjang)
  sebelum menolak akun.
- **D-FV-001 (medium).** Label total checkout menulis "belum pajak" walau PPN eksklusif sudah
  termasuk. Nominal selalu benar.
- **D-FV-003 (low).** Endpoint override alokasi membuang alasan di catatan audit.

Audit jejak menemukan satu permintaan perubahan lama yang belum pernah ditutup (Grok pada `13546dc`):

- **D-FV-004.** Sengketa uang terlambat atau ganda dari Midtrans mencatat total order, bukan nominal
  yang dibayar, dan jawaban Midtrans untuk order lain bisa menandai order ini lunas. Komerce punya
  versi kecilnya. Diperbaiki.
- **D-FV-005 (high, keuangan).** Sengketa tanpa nominal tampil "Rp 0" di `/cpanel` dan satu klik
  "Catat Refund Sengketa" membukukan refund sebesar total order. Sekarang tampil "Nominal tidak
  diketahui" dan refund menunggu nominal yang diketik staf.

Ringkasan semua defect ada di [`defects.tsv`](defects.tsv) (hub) dan
[`lane-defects.tsv`](lane-defects.tsv) (76 temuan lane: 54 fixed, 13 needs-operator, 9 open: D-L3-009 high yang menunggu keputusan 2FA
staf, sisanya low atau medium).

## Keputusan pemilik yang masih terbuka

Akun dan keamanan:

- **Setelah suspensi dicabut**, sesi yang tidak dipakai selama suspensi dan cookie "ingat saya" yang
  tidak dikirim selama suspensi bisa masuk lagi. Menutupnya butuh kolom versi sesi per akun.
- **Token yang terbit tepat saat suspensi** berlaku lagi setelah suspensi dicabut.
- **Email berakhiran `@anonymized.local`** yang dibuat manual tidak bisa login. Pilihannya: larang di
  form pembuatan akun, atau tambah penanda anonimisasi eksplisit.
- **Login `/cpanel` saat akun dicabut di tengah request** bisa mendapat satu redirect sukses; request
  berikutnya ditolak. Kode pemulihan yang sudah terpakai tidak dikembalikan.
- **Batas percobaan login `/cpanel`** berjalan di dua penghitung (milik aplikasi dan milik Shopper)
  yang jendela waktunya bisa berbeda, dan bukan reservasi atomik: saat percobaan bersamaan, satu
  percobaan ekstra bisa lolos dalam satu jendela. Reviewer (Astra) menerimanya dengan syarat Anda
  menyetujuinya.
- **Perbaikan terakhir login `/cpanel` (`2003563`) diterima integrator tanpa ronde review ke-5.**
  Perubahannya persis usulan reviewer dan tesnya gagal sebelum perbaikan, tetapi tes itu hanya
  membandingkan form baru, bukan staf aktif atau tantangan 2FA yang sedang berjalan.
- **Token API mobile untuk akun staf**, HSTS dan Content-Security-Policy (lane L5B).
- **Halaman lupa password `/cpanel`** memberi tahu apakah email punya akun staf (D-L5-9, low).

Uang dan stok:

- **`grand_total` prabayar di Komerce.** Komerce mencatat 219.000, pelanggan membayar 198.200 (baris
  produk + ongkir tanpa diskon, sesuai kontrak Komerce). Pastikan tim keuangan memakai nominal dari
  order, bukan dari Komerce.
- **Order lama tanpa baris pengiriman** tidak mengembalikan stok saat dibatalkan (D-L2-014). Pilih
  gudang tujuan.
- **Retur yang dikembalikan ke stok** belum mengurangi HPP pada order yang masih terbuka.
- **Ekspor settlement tanpa kolom refund**, dan refund masuk periode penjualan, bukan periode refund.
- **Potongan pencairan COD** (ongkir, cashback, biaya layanan) belum tampil di settlement.
- **VA yang tidak bisa dibatalkan (D-L1-005)** tetap bisa dibayar 24 jam setelah order batal.
- **QR lama tetap bisa dibayar setelah bayar ulang (D-L6-04).** Tanyakan pembatalan QR ke Komerce.
- **Sengketa dalam mata uang lain** (mis. 12 USD pada order IDR) di-refund sebagai 12 dalam mata uang
  order. Provider yang ada sekarang tidak bisa membuatnya; hanya relevan bila provider asing ditambah.
- **Pajak keranjang API sebelum alamat diisi (D-L3-011).**

Operasional:

- **6 advisory high di rantai Expo mobile** dan advisory moderate npm web (D-L5A-004..007).
- **Halaman legal** yang diedit di `/cpanel` tidak tampil di halaman publik (dirender dari JSON), dan
  di produksi halaman legal 404 sampai kontak dukungan diisi.
- **Paket Komerce produksi Starter** tidak punya Shipping Delivery API: AWB diisi manual di `/cpanel`.
- **Pembaruan Shopper**: setiap kali `shopper/framework` naik versi, jalankan tes login `/cpanel`
  (`RevokedAccountLoginTest`, `RevokedAccountSessionTest`) dan periksa ulang override `Authenticate`
  dan `Dashboard` Shopper.
- **Load test** belum pernah dijalankan (target README 500 pengguna bersamaan).
- **Lookup webhook dan nomor order** memakai seq-scan di PostgreSQL (D-L7-009). Tambah index bila
  order sudah ribuan.

## Cara kerja

- Satu hub (`oceanmall-qa`) dan delapan worktree lane di `oceanmall-qa-lanes/`, masing-masing dengan
  database dan port sendiri. Kandidat gabungan `qa/candidate` (:8180, PostgreSQL 17, Redis).
- Implementasi oleh Claude Opus 5.5, Codex GPT-6.2 Sol, Gemini 4 Neon, Astra dan SWE-2.1. Setiap
  perubahan yang menyentuh total checkout, status pembayaran, stok, akses akun atau provider direview
  model dari keluarga lain (Grok 4.7 atau Astra) sampai diterima.
- Setiap keputusan tercatat di [`decisions.tsv`](decisions.tsv), setiap agen di
  [`agents.tsv`](agents.tsv), setiap review di [`reviews/`](reviews/).
- Checkout operator di `oceanmall` tidak pernah ditulis, kecuali menyalin skill
  `verify-order-payment-races` ke `.claude/skills/` (folder baru) sesuai permintaan.
- Tidak ada push, PR, deploy, atau transaksi produksi.

## Setup lokal

Satu perintah membangun environment dari file ter-track saja. Lihat [SETUP.md](SETUP.md).

## Checklist go-live

- [ ] PR `qa/production-readiness` ke `staging`, CI hijau
- [ ] `KOMERCE_WEBHOOK_SECRET` dan URL webhook HTTPS terdaftar di Collaborator
- [ ] Password database produksi diganti
- [ ] Queue worker dan scheduler berjalan; deploy mengganti HTTP dan queue worker bersamaan
- [ ] Backup PostgreSQL harian dan alat pelapor error aktif
- [ ] QRISLY tetap mati
- [ ] Keputusan 2FA staf, stok setelah batal, jendela retur, PPN ongkir
- [ ] Kontak dukungan diisi agar halaman legal tidak 404
- [ ] `php artisan providers:status` dan `php artisan komerce:capabilities` di produksi menunjukkan provider yang diharapkan
- [ ] Satu order kecil asli end-to-end (bayar, callback Komerce menandai lunas tanpa simulasi, AWB manual, terima) sebelum dibuka ke publik
- [ ] Ulang suite storefront dan 2FA staf di server produksi setelah deploy (bukti terakhir di `47ecf04`)
- [ ] Satu staf saja yang menyelesaikan sengketa pembayaran
