# Laporan kesiapan produksi OceanMall

Diperbarui 2026-12-11 13:30 WIB. Branch `qa/production-readiness`, berbasis `origin/staging` `de63c69`.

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

| Lane | Cakupan | Stack | Model | Status |
|---|---|---|---|---|
| L1 | Siklus prabayar: VA dan QRIS, booking kurir, tracking, terima barang, kedaluwarsa, batal, refund | PostgreSQL + Redis | Claude Opus 5.5 | berjalan |
| L2 | COD, transfer manual, retur, refund, keuangan dan ekspor | PostgreSQL + Redis | Codex GPT-6.2 Sol | selesai. Review: 5 commit diterima, 2 perlu perubahan. Menunggu putaran perbaikan |
| L3 | Katalog, inventori, promo, pengaturan, role dan permission | PostgreSQL + Redis | Gemini 4 Neon | terhenti (kuota). 13 PASS, 19 belum dites. Review: 4 commit diterima, 3 perlu perubahan. Putaran perbaikan berjalan |
| L4 | Aplikasi Android di emulator, kesesuaian dengan Web | SQLite | Claude Opus 5.5 | berjalan |
| L5A | Advisory dan upgrade dependency | SQLite | Codex GPT-6.2 Sol | selesai dan sudah digabung ke hub |
| L5B | Otorisasi dan batas akses, kontrak API | SQLite | Claude Opus 5.5 | selesai, menunggu review vendor lain |
| L6 | Uang, stok, konkurensi, dan verifikasi formal state order | PostgreSQL | Claude Opus 5.5 | berjalan |
| L7 | Test suite di PostgreSQL, Octane, config cache, seed produksi, scheduler, smoke beban | PostgreSQL + Redis | Gemini 4 Neon, lalu Claude Opus 5.5 | berjalan lagi sejak 13:28 (putaran 3) |

## Kondisi provider

Per 13:20 WIB hanya Claude yang berjalan.

| Provider | Kondisi | Dampak |
|---|---|---|
| Antigravity (Gemini) | kuota habis sekitar 13:05, pulih sekitar 15:05 WIB | L3 dan L7 terhenti di tengah jalan. Semua hasilnya sudah ter-commit |
| Codex | kredit workspace habis sekitar 13:15, butuh isi ulang oleh pemilik workspace | pengganti L3 dan L7 gagal setelah beberapa menit. Pekerjaan setengah jadinya disimpan sebagai commit wip |
| Claude | berjalan | menanggung L1, L4, L5B, L6, satu review, dan thread pengendali |

Antrean pekerjaan yang menunggu provider ada di [PLAN.md](PLAN.md) bagian "Queue". Perbaikan
buatan lane Claude yang menyentuh pembayaran dan akses tidak digabung sebelum direview model dari
vendor lain, jadi itu menunggu Gemini atau Codex.

## Hasil skenario

Dikumpulkan dari semua lane dengan `scripts/qa/collect.py` pada 13:26 WIB. Daftar lengkap ada di
[`scenarios.tsv`](scenarios.tsv). L6 belum menulis daftar skenarionya.

| Lane | PASS | FAIL | BLOCKED | NOT TESTED |
|---|---|---|---|---|
| L1 (berjalan) | 15 | 4 | 1 | 12 |
| L2 (selesai) | 17 | 1 | 2 | 0 |
| L3 (terhenti, 19 tersisa) | 13 | 0 | 0 | 19 |
| L4 (berjalan) | 5 | 0 | 0 | 23 |
| L5A (selesai) | 9 | 0 | 0 | 0 |
| L5B (selesai) | 37 | 1 | 1 | 0 |
| L7 (berjalan lagi) | 0 | 0 | 0 | 17 |
| Total | 96 | 6 | 4 | 71 |

L1 masih berjalan dan sudah mencatat empat FAIL di siklus prabayar: booking otomatis ke Komerce
Delivery setelah order lunas, tampilan keuangan order lunas, kesamaan nominal antara storefront,
order, admin, request ke Komerce dan keuangan, serta keranjang saat login. Lane itu sedang
memperbaikinya, jadi angka ini belum final.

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

Akses dan izin:

- **Isi ulang kredit workspace Codex**, kalau Codex mau dipakai lagi. Tanpa itu pekerjaan berjalan dengan Claude sekarang dan Gemini setelah kuotanya pulih.


- Keputusan apakah perbaikan CI (D-001, D-003, D-004) dibuka sebagai PR ke `staging` sekarang.
  Belum ada yang di-push.
- Izinkan USB debugging di ponsel Android yang terpasang kalau ingin pengujian di perangkat asli.
  Sementara ini pengujian memakai emulator.
- URL tunnel publik yang didaftarkan di Collaborator, kalau pengiriman webhook asli harus diamati.
- Keputusan apakah QRISLY dipakai saat peluncuran. Kalau ya, kirim gambar QRIS statis toko (PNG atau JPG) untuk di-upload ke sandbox. Kalau tidak, tidak ada yang perlu dilakukan dan QRIS tetap jalan lewat Payment API.

## Checklist go-live

Disusun setelah lane melapor.
