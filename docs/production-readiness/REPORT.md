# Laporan kesiapan produksi OceanMall

Diperbarui 2026-12-11 20:25 WIB. Branch `qa/production-readiness`, berbasis `origin/staging` `de63c69`.

## Ringkasan terbaru (16:55 WIB)

- **Pengujian lane hampir selesai, penggabungan belum dimulai.** Dari 189 skenario, 141 PASS,
  9 FAIL, 6 BLOCKED, 33 NOT TESTED. Satu-satunya yang sudah digabung ke hub adalah upgrade dependency.
- **Uji coba gabung sudah dilakukan.** L1 dan L6 masuk bersih ke branch kandidat `qa/candidate`.
  L2 berbenturan dengan L1 di satu file, yaitu nominal yang dikirim ke Komerce saat booking
  (`KomerceDeliveryFulfillment.php`). Keduanya sudah terbukti di sandbox, jadi penyatuannya harus
  menjaga dua-duanya.
- **Review silang belum lengkap.** Perbaikan L1, L5B, sebagian L6, putaran perbaikan L2 dan L3,
  serta L7 belum direview model dari vendor lain. Lima tugas untuk itu sudah disiapkan di
  `briefs/wave3.md`, tetapi belum bisa dijalankan dari sesi ini (lihat "Butuh operator").
- **Patch pendaftaran 2FA staf dihentikan.** Setelah enam putaran perbaikan dan tiga review yang
  menolak, patch itu diparkir di branch `proposal/staff-2fa-enrolment` dan tidak ikut kandidat.
  Patch itu sudah menjadi perancangan ulang alur masuk staf dengan migrasi baru, dan cara staf
  mendaftar 2FA adalah keputusan pemilik. Perbaikan pertamanya yang lebih kecil (`1c6d642`) tetap dipakai.
- **L4 (Android) masih berjalan** di SWE-2.1. Ponsel fisik sekarang sudah terotorisasi di adb.

## Perkembangan 18:15 sampai 20:25 WIB

- **Kandidat gabungan hijau di dua database.** `qa/candidate` memuat L1, L6, L3 (dengan L5B) dan
  L7. PHPUnit: 1.548 dari 1.548 di SQLite, 1.547 lulus dan 1 dilewati di PostgreSQL 17. Lint
  bersih. Suite browser storefront 24 dari 24. Probe akses L5B 30 lulus. Rekonsiliasi 0 pelanggaran.
- **L4 (Android) selesai: 28 dari 28 skenario PASS menurut lane.** Build debug dan release ada,
  aplikasi terpasang di emulator, pemeriksaan mobile dan 31 test lulus. Hub memutar ulang dua alur
  Maestro: peluncuran pertama lulus, alur jelajah dan cari gagal di langkah `hideKeyboard`
  (masalah harness yang dicatat lane sendiri, belum ditelusuri lebih jauh).
- **Total skenario sekarang: 189, yaitu 163 PASS, 9 FAIL, 6 BLOCKED, 11 NOT TESTED.**
- **Dua benturan menunggu integrator:** L2 dengan L1 (nominal booking ke Komerce) dan L4 dengan L1
  (keranjang saat login web, diperbaiki dua kali dengan cara berbeda).
- **Review silang antar vendor belum berjalan.** T3 masih menolak delegasi dari thread ini.
- Store build Android belum bisa dibuat: host produksi, kontak dukungan, upload key, proyek EAS,
  dan akun layanan Play belum ada (D-L4-001, butuh pemilik).

## Rekomendasi

**Belum diputuskan. Lane skenario masih berjalan.**

Per pembaruan ini, head `staging` sendiri belum layak rilis. CI-nya merah, jadi dua commit
terakhir (2.932 baris tambahan) tidak pernah di-build atau dites di CI. Perbaikannya baru ada di
branch ini. Selain itu lane sudah melaporkan defect kritis di hak akses staf dan 2FA panel admin
(lihat "Temuan sementara dari lane").

## Posisi saat ini

| Kriteria | Status | Bukti |
|---|---|---|
| 1. Setup lokal bisa diulang | TERVERIFIKASI di sembilan environment | [SETUP.md](SETUP.md), `scripts/qa/from-zero.sh` |
| 2. Web bisa di-build dan jalan | TERVERIFIKASI | `evidence/setup/07-npm-build.txt`, storefront dan `/cpanel` menjawab 200 |
| 2. Android bisa di-build dan jalan | BELUM DITES | lane L4 berjalan, emulator sudah hidup |
| 3. Alur bisnis kritis | BELUM DITES sampai tuntas | lane L1 sampai L4 berjalan |
| 4. Sandbox Komerce | koneksi TERVERIFIKASI, alur masih dites | `evidence/komerce/` |
| 5. Konsistensi antar modul | BELUM DITES | lane L6 membangun pemeriksa rekonsiliasi |
| 6. Akurasi uang dan stok | BELUM DITES | lane L1, L2, L6 |
| 7. Tidak ada release blocker | BELUM. 2 defect high dari hub, ditambah defect kritis laporan lane yang belum direview | [defects.tsv](defects.tsv) |
| 8. Batas keamanan | BELUM DITES sampai tuntas | lane L5A dan L5B berjalan |
| 9. Kegagalan dan pemulihan | BELUM DITES | lane L1, L2, L4 |
| 10. Tidak ada regresi | PHPUnit 1438/1438 di SQLite, 1423/1438 di PostgreSQL, Playwright 23/24 | `evidence/baseline/` |
| 11. Risiko terdokumentasi | sedang berjalan | file ini |

Status skenario hanya memakai PASS, FAIL, BLOCKED, atau NOT TESTED. PASS hanya sah kalau ada
bukti dari permukaan nyata (browser, emulator, API sandbox, database). Unit test hijau saja
bukan PASS.

## Setup lokal

Satu perintah membangun environment yang berfungsi dari file ter-track saja. Lihat [SETUP.md](SETUP.md).

## Cakupan fitur dan alur bisnis

Tiap lane memetakan fitur dan menulis daftar skenario dari kode sebelum menjalankan apa pun.
Hasilnya digabung ke [`scenarios.tsv`](scenarios.tsv) saat lane melapor.

| Lane | Cakupan | Model | Hasil | Status |
|---|---|---|---|---|
| L1 | Siklus prabayar: VA dan QRIS, booking kurir, tracking, terima barang, kedaluwarsa, batal, refund | Claude Opus 5.5 | 26 PASS, 3 FAIL, 2 BLOCKED, 1 NOT TESTED | selesai, 5 perbaikan menunggu review vendor lain |
| L2 | COD, transfer manual, retur, refund, keuangan dan ekspor | Codex GPT-6.2 Sol, lalu Grok 4.7 dan Astra | 17 PASS, 1 FAIL, 2 BLOCKED | selesai, putaran perbaikan menunggu review ulang |
| L3 | Katalog, inventori, promo, pengaturan, role dan permission | Gemini 4 Neon, lalu Grok 4.7 dan Astra | 21 PASS, 1 FAIL, 10 NOT TESTED | putaran perbaikan menunggu review ulang, 10 skenario tersisa |
| L4 | Aplikasi Android di emulator, kesesuaian dengan Web | Claude Opus 5.5, lalu SWE-2.1 | 6 PASS, 22 NOT TESTED | masih berjalan |
| L5A | Advisory dan upgrade dependency | Codex GPT-6.2 Sol | 3 PASS | selesai dan sudah digabung ke hub |
| L5B | Otorisasi dan batas akses, kontrak API | Claude Opus 5.5 | 37 PASS, 1 FAIL, 1 BLOCKED | selesai, 7 perbaikan menunggu review vendor lain |
| L6 | Uang, stok, konkurensi, verifikasi formal state order | Claude Opus 5.5, lalu Astra | 16 PASS, 2 FAIL | selesai, sebagian sudah direview Grok, QRISLY masih terbuka |
| L7 | PostgreSQL, Octane, config cache, seed produksi, scheduler | Gemini 4 Neon, lalu Grok 4.7 dan Astra | 15 PASS, 1 FAIL, 1 BLOCKED | selesai, perbaikan menunggu review |

## Kondisi provider

| Provider | Kondisi per 16:55 WIB |
|---|---|
| Claude | pulih 16:10 WIB setelah limit 5 jam habis pada 13:57 |
| Antigravity (Gemini) | kuota habis 13:05, seharusnya pulih sekitar 15:05, belum dicoba lagi |
| Codex | kredit workspace habis sejak 13:15 |
| Cursor (Grok 4.7) | dipakai sejak 14:10. Gemini lewat Cursor ditolak karena di luar kuota mingguan |
| Devin (Astra, SWE-2.1) | dipakai sejak 14:10 |

Dari sesi Claude yang dilanjutkan ini, T3 menolak delegasi baru dengan `parent_not_active`.
Membaca thread masih bisa. Langkah berikutnya tertulis di [RESUME.md](RESUME.md).

## Hasil skenario

Dikumpulkan dari semua lane dengan `scripts/qa/collect.py` pada 16:50 WIB. Daftar lengkap ada di
[`scenarios.tsv`](scenarios.tsv).

| Lane | PASS | FAIL | BLOCKED | NOT TESTED |
|---|---|---|---|---|
| L1 | 26 | 3 | 2 | 1 |
| L2 | 17 | 1 | 2 | 0 |
| L3 | 21 | 1 | 0 | 10 |
| L4 (berjalan) | 6 | 0 | 0 | 22 |
| L5A | 3 | 0 | 0 | 0 |
| L5B | 37 | 1 | 1 | 0 |
| L6 | 16 | 2 | 0 | 0 |
| L7 | 15 | 1 | 1 | 0 |
| Total | 141 | 9 | 6 | 33 |

Angka ini laporan lane. Yang sudah diuji ulang hub: suite dan probe L5B, suite L2, suite L3
(1.478 lulus pada state yang di-commit), dan upgrade dependency di dua database.

Temuan L1 yang penting, semuanya dengan sandbox Komerce asli:

- Setiap order dengan kupon ditolak Komerce dan tidak pernah di-booking (D-L1-002, D-L1-003, diperbaiki).
- Batal dengan tiket refund lalu mencatat refund membuat refund terhitung dua kali (D-L1-006, diperbaiki).
- Laporan PPN keuangan (37.301) berbeda dari order dan faktur (36.210) (D-L1-004, butuh keputusan pajak).
- Komerce tidak punya pembatalan VA yang berfungsi, jadi VA order yang dibatalkan tetap bisa dibayar 24 jam (D-L1-005).
- Membatalkan order lunas yang sudah di-booking tidak melepas stoknya (D-L1-007).
- BNI VA menjawab HTTP 500 di sandbox, tiga dari tiga percobaan. Sembilan bank lain menerbitkan VA.

Temuan L6 dan L7 yang penting:

- Model TLA+ lulus 12 dari 12 aturan untuk Payment API dan transfer manual. Untuk QRISLY satu aturan
  gagal: setelah pembayaran pertama lunas dan direfund staf, tagihan kedua masih bisa dibuka.
  QRISLY jangan diaktifkan sebelum itu selesai.
- Dugaan state bocor di sidebar admin pada Octane tidak terulang setelah cara ukurnya diperbaiki.
  Yang nyata adalah pengaturan CSA yang tersimpan di worker (D-L7-006, diperbaiki).
- Di PostgreSQL, suite L7 lulus 1.443 dengan 1 dilewati. Suite storefront di Octane lulus 24 dari 24.

Skenario kritis yang bukan PASS dan sudah punya putusan:

- **L2-019 FAIL.** Jendela retur yang sudah lewat terbuka lagi setelah staf menyimpan catatan di order (D-L2-006). Butuh keputusan pemilik, lihat "Butuh operator".
- **L2-003 BLOCKED.** Booking COD ke Komerce berhasil dengan nominal Rp261.100 setelah perbaikan D-L2-004. Permintaan pickup J&T EZ dan SPXSTD di sandbox dibalas `failed` tanpa AWB dan tanpa alasan.
- **L2-005 BLOCKED.** Sandbox tidak mengeluarkan AWB, scan penolakan, atau scan retur ke pengirim. Setoran COD lulus dengan pengiriman yang disimulasikan lokal. Pencairan kurir yang asli belum terverifikasi.

### Lane L2 (COD, transfer manual, retur, refund, keuangan)

Selesai 12:55 WIB. Delapan ekspor keuangan cocok untuk lima order: diterima Rp1.688.200,
direfund Rp583.000, bersih Rp1.105.200. Tujuh defect diperbaiki, satu menunggu keputusan pemilik.

Yang hub periksa ulang:

- Tiap commit perbaikan hanya berisi perbaikan dan test-nya. Dua baris yang dihapus dari test lama diganti assertion yang lebih ketat.
- Suite PHPUnit di worktree L2 awalnya gagal 8 dari 1440. Penyebabnya flag `SHIPPING_COMBINE_ZONE_OPTIONS=true` di `.env` lane yang bocor ke test, bukan kode L2. Dengan flag dinetralkan, 31 dari 31 test terkait lulus. Kebocoran itu dicatat sebagai D-014 dan sudah diperbaiki di hub.
- Dua dari tiga spec browser yang diulang lulus. Spec lampiran bukti retur gagal saat diulang karena order-nya sudah punya permintaan retur. Bukti rekamannya sah, tapi spec itu belum bisa diulang dari environment bersih.
- Review oleh Claude Opus 5.5 (keluarga model lain dari pembuatnya) selesai 13:14 WIB. Hasil lengkap ada di [reviews/l2-r1.md](reviews/l2-r1.md). Belum ada yang digabung.

Putusan review:

| Commit | Defect | Putusan |
|---|---|---|
| `f40a351` | D-L2-001 customer melampirkan bukti retur | diterima, butuh test sisi server |
| `46eaa61` | D-L2-003 staf membuka bukti retur | diterima, butuh test sisi server |
| `dabca60` | D-L2-004 COD di-booking sesuai nominal checkout | diterima |
| `2ce1d63` | D-L2-007 pickup tampil terjadwal setelah diterima kurir | diterima |
| `bbd9d47` | D-L2-008 order batal terbaca batal | diterima |
| `147595d` | D-L2-002 penjualan yang direfund tetap di laporan | perlu perubahan |
| `fee63ec` | D-L2-005 tidak ada persetujuan kedua setelah lunas | perlu perubahan |

Dua keberatan reviewer, masing-masing dibuktikan dengan test yang gagal:

- **Laporan keuangan.** Order lunas yang dibatalkan staf lalu direfund hilang dari semua laporan. Kalau filternya saja yang dibuang, refund terhitung dua kali karena tiket refund yang masih menunggu ikut dijumlah.
- **Bukti transfer.** Setelah refund sebagian, bukti transfer yang masih pending bisa disetujui. Akibatnya tercatat pembayaran kedua, status kembali Lunas, dan refund tersembunyi. Lane L6 sudah menutup celah ini di `MarkOrderPaid` (commit `c2643ad` di branch-nya), dan itu juga menunggu review.

Yang terlewat menurut reviewer: halaman antrean retur belum punya tautan bukti, dan order Komerce yang dibatalkan tetap berstatus pengiriman `shipped` kalau paketnya sudah di-booking tapi belum dapat AWB.

## Temuan sementara dari lane

Ini laporan lane sendiri. **Belum direview dan belum digabung ke hub.** Tiap perbaikan yang
menyentuh total checkout, status pembayaran, alokasi stok, akses akun, atau pergantian provider
akan direview model dari keluarga lain sebelum digabung.

| Id | Severity | Status lane | Apa |
|---|---|---|---|
| D-L3-001 | critical | diperbaiki | `/cpanel/setting/team` crash HTTP 500, dan aksi admin hanya dijaga oleh `access_setting` |
| D-L3-002 | critical | diperbaiki | Staf non-admin dengan `access_setting` bisa menaikkan permission sendiri atau mengubah role customer |
| D-L3-004 | critical | diperbaiki | 2FA wajib untuk staf mengunci semua staf di produksi, dan bisa dilewati lewat header `X-Livewire` atau route `/cpanel/*` kustom |
| D-L3-006 | critical | diperbaiki | Mengaktifkan, mematikan, atau membuat ulang 2FA di `/cpanel/profile` diam-diam tidak melakukan apa-apa |
| D-L3-003 | high | diperbaiki | Staf tanpa permission order bisa melihat faktur pajak customer dan RecentOrders di dashboard |
| D-L3-005 | high | diperbaiki | Login customer atau staf yang disuspend di `/cpanel/login` crash HTTP 500 |
| D-L2-004 | (uang) | diperbaiki | Paket COD di-booking ke kurir dengan nominal yang tidak sama dengan nominal checkout |
| D-L2-005 | (uang) | diperbaiki | Bukti transfer tambahan masih bisa disetujui setelah pembayaran tercatat |
| D-L2-002 | (keuangan) | diperbaiki | Penjualan yang direfund hilang dari laporan keuangan |
| D-L2-001, D-L2-003 | (retur) | diperbaiki | Customer storefront tidak bisa melampirkan bukti retur, dan staf order tidak melihat tautan bukti |
| D-L2-007 | (fulfilment) | diperbaiki | Pickup tampil terjadwal sebelum kurir menerimanya |
| D-L7-003 | (stok) | diperbaiki | Urutan baris alokasi dan shipment tidak stabil di PostgreSQL karena query tanpa urutan eksplisit |
| D-L3-007 | low | terbuka | Route `/cpanel/setting/analytics` yang tidak tertaut di UI menjawab HTTP 500 |

Severity dalam kurung berarti lane belum mengisi tingkatnya. Hub menetapkannya saat review.

### Lane L5B (otorisasi dan batas akses)

Selesai 13:27 WIB di Claude Opus 5.5. 37 PASS, 1 FAIL, 1 BLOCKED, semuanya dengan request nyata
ke environment-nya. Sembilan defect, tujuh diperbaiki. **Belum direview vendor lain dan belum
digabung.**

| Id | Severity | Status lane | Apa |
|---|---|---|---|
| D-L5-1 | critical | diperbaiki | Staf yang sudah punya 2FA bisa masuk `/cpanel` hanya dengan password, dengan login lewat halaman `/login` storefront. Berlaku juga di mode produksi |
| D-L5-2 | high | diperbaiki | Customer, atau staf yang diturunkan saat tab masih terbuka, bisa memutar ulang snapshot Livewire `/cpanel` dan membaca nama dan e-mail customer lain |
| D-L5-3 | medium | diperbaiki | Manager tanpa izin bisa membuka faktur staf order mana pun (sama dengan D-L3-003) |
| D-L5-4 | medium | diperbaiki | Halaman order customer mengirim harga pokok per item dan angka settlement toko ke browser |
| D-L5-5 | medium | diperbaiki | Cookie sesi dan XSRF tanpa flag Secure di https |
| D-L5-6 | medium | diperbaiki | Tidak ada header anti-framing dan nosniff |
| D-L5-7 | low | diperbaiki | Halaman lupa password memberi tahu apakah sebuah e-mail terdaftar |
| D-L5-8 | medium | butuh operator | Contoh deploy di README memuat `DB_PASSWORD` sejak 2026-08-06. Sudah dihapus dari file, tetapi tetap ada di riwayat git |
| D-L5-9 | low | terbuka | Halaman lupa password `/cpanel` (komponen vendor) masih mengungkap e-mail staf |

Yang bertahan saat diuji: akses satu customer ke data customer lain di web dan API, keranjang,
penyimpanan file privat, akses pengunjung dan customer ke semua halaman `/cpanel`, tanda tangan
webhook, batas percobaan login, kode dua langkah API, pencabutan token, reset password,
verifikasi e-mail, hapus akun, upload, dan payload script di 13 halaman.

L3 dan L5B sama-sama mengubah kode 2FA staf dan izin faktur. Agen putaran perbaikan menyatukan
keduanya di branch L3 supaya hasilnya satu desain.

### Review perbaikan L3 (akses staf, role, 2FA)

Direview Claude Opus 5.5 (keluarga model lain dari pembuatnya), selesai 13:20 WIB. Hasil lengkap
ada di [reviews/l3-r1.md](reviews/l3-r1.md). Tiap perbaikan yang dicabut membuat test-nya gagal,
dan tidak ada assertion yang dilemahkan.

| Commit | Defect | Putusan |
|---|---|---|
| `1e4338e` | D-L3-001 halaman tim dan aksi khusus admin | diterima |
| `6a802ef` | D-L3-005 login staf membalas pesan, bukan HTTP 500 | diterima |
| `fd49f5c` | D-L3-006 listener Livewire dipulihkan | diterima |
| `bfeed6e` | D-L3-008 keranjang menolak ubah jumlah produk yang tidak tersedia | diterima |
| `99b09ed` | D-L3-002 role dan permission | perlu perubahan |
| `068cae0` | D-L3-003 izin baca order di faktur | perlu perubahan |
| `619a032` | D-L3-004 kewajiban 2FA di semua route | perlu perubahan, paling serius |

Tiga celah yang masih terbuka menurut reviewer, masing-masing dibuktikan dengan test:

- **2FA masih bisa dilewati.** Admin yang belum mendaftar 2FA diarahkan ke halaman profil. Dari
  sana satu request Livewire bisa membuka panel "buat anggota tim" dan membuat akun staf baru.
- **Manager masih bisa mengundang staf.** Manager yang hanya punya `access_setting` bisa
  mengundang anggota baru ke role manager.
- **Faktur pajak terbuka untuk izin yang salah.** Staf dengan `browse_orders` tanpa `read_orders`
  ditolak di detail order tetapi bisa membuka faktur pajaknya.

Dua hal lain dari review ini:

- **2FA dianggap aktif sebelum kode dikonfirmasi.** Shopper menghitung 2FA aktif begitu secret
  disimpan. Menekan "aktifkan" sudah memenuhi kewajiban walau QR tidak pernah dipindai. Ini
  perilaku vendor dan sudah ada sebelumnya.
- **Catatan deploy.** Setelah Shopper 2.12.4 dan kewajiban 2FA aktif di produksi, semua staf yang
  sudah punya 2FA akan keluar otomatis satu kali setelah deploy.

Putaran perbaikan untuk L2 dan L3 berjalan sejak 13:22 WIB di Claude Opus 5.5. Hasilnya tetap
harus direview model dari vendor lain sebelum digabung.

## Defect dari hub

Daftar lengkap dengan bukti ada di [defects.tsv](defects.tsv).

| Id | Severity | Status | Apa |
|---|---|---|---|
| D-001 | high | diperbaiki di sini (`86609c1`), belum di `staging` | CI merah di `staging`. ESLint gagal, jadi build dan PHPUnit tidak jalan untuk dua commit |
| D-010 | high | sebagian besar diperbaiki di sini (`cf2b8d5`, `20a2663`, `cb63304`) | Dependency yang terkunci punya kerentanan yang sudah diketahui. Setelah upgrade: PHP 0 advisory di produksi (2 medium di alat development), npm web 14 moderate, npm mobile 6 high dan 11 moderate. Enam high di mobile ada di rantai Expo dan butuh keputusan pemilik. CI masih menyembunyikan audit PHP |
| D-003 | medium | diperbaiki di sini (`7ac5e1a`) | Test suite macet 30 detik per panggilan provider yang tidak di-fake di Mac dengan Herd atau Valet |
| D-009 | medium | diperbaiki di skrip setup, README masih terbuka | README tidak pernah menjalankan `storage:link`, jadi gambar produk tidak tampil di environment baru |
| D-011 | medium | lane L7 sudah commit perbaikan, belum direview | 14 dari 1438 test tidak lulus di PostgreSQL, database produksi |
| D-005 | medium | terbuka | `vue-tsc` gagal dengan 3 error tipe dan tidak dijalankan CI |
| D-004 | low | diperbaiki di sini (`b72548e`) | `composer.lock` tidak sinkron dengan `composer.json` |
| D-014 | low | diperbaiki di sini (`fd8c115`) | Suite PHPUnit membaca dua flag pengiriman dari `.env` developer, sehingga 8 test bisa gagal tanpa perubahan kode |
| D-002, D-006, D-007, D-008, D-012, D-013 | low | terbuka | URL clone di README, gudang hasil seed tanpa pin point, lock SQLite di setup dev bawaan, build menulis ulang file ter-track, test checkout Playwright yang balapan, QRISLY tidak bisa diaktifkan dari aplikasi |

## Validasi sandbox Komerce

Diverifikasi ke sandbox asli pada 2026-12-11 (`evidence/komerce/`).

| Produk | Hasil |
|---|---|
| Shipping Cost (`rajaongkir.komerce.id`) | berhak, menjawab 200 |
| Shipping Delivery (`api-sandbox.collaborator.komerce.id`) | berhak, menjawab 200 |
| Payment API (sandbox) | berhak, katalog metode menjawab 200 |
| QRIS lewat Payment API | aktif dengan empat kunci yang ada. Tidak butuh konfigurasi tambahan |
| QRISLY (produk terpisah) | tidak aktif. Komerce tidak menerbitkan QRIS id sebagai kunci. Menurut kontrak QRISLY, toko meng-upload gambar QRIS statis miliknya satu kali (`upload-qris`) dan Komerce membalas `qris_id`. Langkah itu belum dilakukan, jadi aplikasi otomatis memakai Payment API |
| Paket yang disimpulkan aplikasi | komship |

Lane L1 sudah membuat order VA di sandbox dan menandainya lunas lewat `komerce:simulate-payment`
(bukti di worktree L1, belum digabung).

Yang tidak bisa diverifikasi dari laptop adalah pengiriman webhook asli. Komerce tidak bisa
menjangkau `127.0.0.1` dan belum ada URL webhook yang didaftarkan. Penanganan webhook diuji
dengan request bertanda tangan lokal dan `komerce:simulate-payment`. Setiap hasil seperti itu
diberi label simulasi.

## Hasil regresi

| Suite | Hasil | Lokasi |
|---|---|---|
| PHPUnit di SQLite | 1438 lulus, 10.537 assertion, 123 detik | `evidence/baseline/phpunit-after-hermetic-hosts.txt` |
| PHPUnit di PostgreSQL 17 | 1423 lulus, 4 gagal, 10 error, 1 dilewati (D-011) | `evidence/baseline/phpunit-postgresql.txt` |
| ESLint | bersih setelah D-001 | `npm run lint:check` |
| vue-tsc | 3 error (D-005) | `npm run types:check` |
| Mobile typecheck, format, token warna | lulus | `cd mobile && npm run check` |
| Unit test mobile | 31 lulus | `cd mobile && npm test` |
| Suite storefront Playwright (24 test), baseline | 23 lulus, 1 gagal (D-012) | `evidence/baseline/playwright-storefront.txt` |
| Suite storefront Playwright sesudah upgrade dan pin point gudang diisi | 24 lulus | `evidence/l5a/hub-playwright-after-merge.txt` |
| PHPUnit hub sesudah upgrade digabung | 1438 lulus | `evidence/l5a/hub-phpunit-sqlite-after-merge.txt` |
| Audit dependency sebelum upgrade | PHP 166 advisory, npm web 27, npm mobile 25 (D-010) | `evidence/security/composer-audit.json` |
| Audit dependency sesudah upgrade | PHP 0 di produksi, npm web 14 moderate, npm mobile 6 high dan 11 moderate | `lanes/l5a/evidence/` |
| PHPUnit sesudah upgrade, SQLite | 1438 lulus | `evidence/l5a/phpunit-sqlite-after-upgrade.txt` |
| PHPUnit sesudah upgrade, PostgreSQL 17 | 14 test yang sama dengan baseline tidak lulus, tidak ada kegagalan baru | `evidence/l5a/phpunit-postgresql-after-upgrade.txt` |

## Risiko dan blocker yang tersisa

Yang ditemukan sejauh ini. Empat yang pertama dilaporkan sendiri oleh `php artisan komerce:uat`.

- Belum ada monitoring error (tidak ada Sentry, Pulse, Horizon, atau Nightwatch). Booking AWB yang
  gagal hanya terlihat di metadata shipment.
- Belum ada paket atau job backup database.
- Belum pernah ada load test. README menyebut target 500 pengguna bersamaan.
- `KOMERCE_WEBHOOK_SECRET` kosong di `.env` operator. Produksi membutuhkannya, plus URL webhook
  HTTPS publik yang didaftarkan di Collaborator.
- QRISLY tidak bisa dites sampai gambar QRIS statis toko di-upload. QRIS lewat Payment API tidak terpengaruh.
- Tidak ada layar atau command di aplikasi yang menjalankan upload QRISLY itu (D-013). Mengaktifkan QRISLY berarti memanggil API secara manual lalu mengisi `.env`.
- Shipping Cost tidak punya sandbox. Kuncinya punya kuota harian yang dipakai bersama semua pengujian.
- Provider Codex menolak brief yang menggambarkan pengujian keamanan, jadi uji otorisasi dipindah ke Claude.

## Butuh operator

Keputusan bisnis dari lane L2:

- **Jendela retur.** Kode menolak retur setelah 7 hari, dihitung dari perubahan terakhir pada
  order (`app/Actions/Account/SubmitReturnRequest.php:58`). Akibatnya catatan staf membuka lagi
  jendela yang sudah lewat. Teks legal di `mobile/lib/legal-content.json` menyebut 2x24 jam setelah
  paket diterima. Dua hal perlu diputuskan: titik mulai (paket diterima kurir, konfirmasi
  customer, atau pengecualian staf yang tercatat) dan lamanya (7 hari atau 2x24 jam).
- **Arti settlement dan kolom refund.** Ekspor settlement berisi Bruto, Biaya Gateway, dan Net
  Settlement, tanpa refund. Perlu diputuskan apakah settlement berarti pencairan gateway sebelum
  refund, atau refund harus tampil sebagai kolom.
- **Periode refund.** Refund dicatat di periode penjualannya. Refund bulan Desember mengubah
  laporan PPN November yang sudah diekspor. Perlu diputuskan apakah refund masuk periode penjualan
  atau periode refund.
- **Potongan pencairan COD.** Penjualan COD tercatat bruto Rp289.000. Booking di Komerce membawa
  ongkir, cashback, dan biaya layanan COD terpisah. Perlu diputuskan bagaimana kas bersih, biaya
  provider, dan potongan ongkir tampil di settlement, dan laporan mana yang dipakai tim keuangan
  untuk rekonsiliasi.

Keputusan dari lane L5B:

- **Password database di riwayat git.** Pastikan produksi memakai password yang berbeda dari
  contoh di README, atau ganti password-nya.
- **Jalur 2FA staf di produksi.** Pilihannya: staf mendaftar 2FA di `/cpanel`
  (`SHOPPER_ENABLED_TWO_FACTOR=true`), atau di storefront lewat `/settings/security`. Sekarang
  kewajiban 2FA aktif di produksi tetapi layar pendaftarannya di `/cpanel` tersembunyi secara bawaan.
- **Token API mobile untuk akun staf.** Admin yang mendaftar 2FA di `/cpanel` mendapat token API
  customer hanya dengan password. Token itu tidak menjangkau `/cpanel`. Pilihannya: minta kode
  juga, tolak staf di API mobile, atau biarkan.
- **HSTS dan Content-Security-Policy.** Belum ada. HSTS tempatnya di Nginx. CSP butuh daftar
  domain pihak ketiga yang disepakati.

Keputusan dari lane L1 dan L3:

- **Pajak atas ongkir.** Laporan PPN keuangan menghitung 37.301, sedangkan order, faktur, dan
  admin menghitung 36.210. Perlu diputuskan apakah ongkir kena PPN.
- **VA yang tidak bisa dibatalkan.** Komerce tidak punya pembatalan VA yang berfungsi. Order yang
  dibatalkan masih bisa dibayar lewat VA lamanya sampai 24 jam, dan bayar ulang ditolak selama VA
  lama masih pending. Perlu diputuskan perlakuannya, dan perlu ditanyakan ke Komerce.
- **Stok saat order lunas dibatalkan setelah booking.** Stok tetap tertahan. Test yang ada
  menganggap "sudah ada AWB berarti barang sudah keluar gudang". Perlu diputuskan kapan stok dilepas.
- **Pajak di keranjang tanpa negara.** Keranjang tanpa alamat tidak menampilkan pajak, sementara
  harapan kesiapan menyebut PPN eksklusif tampil di total (D-L3-011).
- **Cara staf mendaftar 2FA.** Ini juga menentukan nasib patch yang diparkir. Pilihan yang lebih
  kecil: staf mendaftar lewat `/settings/security` yang sudah punya langkah konfirmasi kode.

Akses dan izin:

- **Jalankan ulang thread ini atau buka thread baru** supaya delegasi agen bisa dipakai lagi.
  Thread baru lebih hemat kuota karena tidak membawa riwayat panjang.

- **Isi ulang kredit workspace Codex**, kalau Codex mau dipakai lagi. Tanpa itu pekerjaan berjalan dengan Claude sekarang dan Gemini setelah kuotanya pulih.


- Keputusan apakah perbaikan CI (D-001, D-003, D-004) dibuka sebagai PR ke `staging` sekarang.
  Belum ada yang di-push.
- Izinkan USB debugging di ponsel Android yang terpasang kalau ingin pengujian di perangkat asli.
  Sementara ini pengujian memakai emulator.
- URL tunnel publik yang didaftarkan di Collaborator, kalau pengiriman webhook asli harus diamati.
- Keputusan apakah QRISLY dipakai saat peluncuran. Kalau ya, kirim gambar QRIS statis toko (PNG atau JPG) untuk di-upload ke sandbox. Kalau tidak, tidak ada yang perlu dilakukan dan QRIS tetap jalan lewat Payment API.

## Checklist go-live

Disusun setelah lane melapor.
