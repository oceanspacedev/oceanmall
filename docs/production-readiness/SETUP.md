# Setup lokal dari nol

Diverifikasi 2026-12-11 di macOS (Apple M4) pada `origin/staging` `de63c69` ditambah branch ini.
Sembilan environment dibangun hanya dari file ter-track. Hub dibangun dengan langkah manual di
bawah, delapan lainnya dengan skrip. Tujuh berhasil pada percobaan pertama. Satu berhasil setelah
diulang, karena dua `git worktree add` berjalan bersamaan. Bangun environment satu per satu.

## Yang dibutuhkan mesin

| Alat | Versi yang dipakai | Catatan |
|---|---|---|
| PHP | 8.4.28 | 8.3 gagal di platform check Composer (`roave/better-reflection` butuh 8.4) |
| Composer | 2.11 | tidak butuh kredensial. `composer.json` tidak menyebut repository privat, dan instalasi berjalan tanpa kredensial apa pun. README masih meminta `auth.json` Shopper |
| Node / npm | 22.22 / 10.9 | |
| Redis | 8 | hanya untuk stack produksi |
| Docker (OrbStack) | 29.8 | hanya untuk stack produksi, menjalankan PostgreSQL |
| Playwright Chromium | 1.62 | `npx playwright install chromium`, sekali per mesin |

## Satu perintah

```bash
# Setup development sesuai README: SQLite, session, cache dan queue di database
scripts/qa/from-zero.sh ../oceanmall-dev 8200

# Stack produksi sesuai README di mesin ini: PostgreSQL 17, session, cache dan queue di Redis
docker run -d --name oceanmall-qa-pg --restart unless-stopped \
  -e POSTGRES_USER=oceanmall -e POSTGRES_PASSWORD=oceanmall_qa_local -e TZ=Asia/Jakarta \
  -p 127.0.0.1:54329:5432 postgres:17-alpine
QA_REDIS_DB=12 scripts/qa/from-zero.sh ../oceanmall-parity 8210 --profile parity
```

Skrip membuat git worktree, lalu menjalankan persis langkah README: `composer install`, `.env`
dari `.env.example`, `key:generate`, `migrate`, `db:seed`, `npm ci`, `npm run build`. Skrip juga
menjalankan `storage:link`, yang tidak ada di README (defect D-009). Terakhir skrip menyalakan web
server, queue worker dan scheduler, dan gagal kalau storefront tidak menjawab 200. Waktunya 20
sampai 45 detik dengan cache paket yang sudah hangat.

Kunci provider disalin dari `.env` yang ditunjuk `QA_ENV_SOURCE` (bawaan: checkout tempat skrip
dijalankan). Nilainya tidak pernah dicetak. Tanpa kunci, toko tetap jalan dengan pembayaran manual
dan ongkir zona, seperti bagian README "Running without Komerce".

## Langkah yang sama secara manual

```bash
composer install
cp .env.example .env          # lalu isi kunci KOMERCE_*
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed
php artisan storage:link      # tidak ada di README: tanpa ini gambar produk tidak tampil (HTTP 403)
npm ci
npm run build
scripts/qa/services.sh up     # web di port APP_URL, queue:work, schedule:work
```

Storefront ada di `APP_URL`, admin di `/cpanel`. Seed membuat `admin@oceanmall.test` dan
`customer@oceanmall.test`, keduanya dengan password `password123`, 100 customer demo, 115 produk
dengan 820 varian, satu gudang, satu diskon (`OCEAN10`) dan 50 order demo.

`scripts/qa/services.sh up|down|restart|status` mengelola ketiga layanan. Worker-nya `queue:work`
seperti di produksi, jadi jalankan `restart` setelah mengubah kode PHP.

## Pemeriksaan yang harus lulus di environment baru

```bash
php -d memory_limit=1G vendor/bin/phpunit    # 1438 test, sekitar 2 menit
npm run lint:check
cd mobile && npm ci && npm run check && npm test
php artisan komerce:capabilities             # produk Komerce mana yang diizinkan kuncinya
php artisan providers:status                 # provider mana yang menjual pembayaran dan pengiriman
```

## Hal yang mengejutkan di environment baru

- **Gudang hasil seed tidak punya pin point peta.** Komerce Delivery tidak bisa memberi tarif
  tanpanya. Isi latitude dan longitude lokasi di `/cpanel` (defect D-006).
- **`npm run build` menulis ulang sekitar 250 file ter-track** di `resources/js/actions` dan
  `resources/js/routes`. Itu hasil build. Kembalikan sebelum commit dengan
  `git checkout -- resources/js/actions resources/js/routes` (defect D-008).
- **Di Mac dengan Herd atau Valet**, hostname `.test` diarahkan ke resolver lokal. Kalau resolver
  itu mati, tiap lookup memakan 30 detik. Test suite di branch ini sudah tidak bergantung padanya
  (defect D-003). Di `staging` suite masih macet.
- **SQLite terkunci saat ramai.** Saat web server dan queue worker menulis bersamaan, job antrean
  bisa gagal dengan "database is locked" (defect D-007). Stack produksi tidak mengalaminya.
- **Di `staging`, `composer install` memperingatkan lock file tidak sinkron** (defect D-004,
  sudah diperbaiki di branch ini). Instalasi tetap berhasil dan kedua patch terpasang.
- **Pembayaran sandbox tidak bisa diselesaikan di browser, dan Komerce tidak bisa memanggil laptop.**
  `php artisan komerce:simulate-payment ORD-...` menandai order lunas lewat jalur pembayaran asli.
- **Layanan harus lepas dari shell yang menyalakannya.** Sebagian runner agen mematikan proses
  anak begitu perintah selesai. `scripts/qa/services.sh` menyalakan tiap layanan di session
  sendiri karena itu.

## Android

Diisi lane L4 setelah build di emulator terbukti.
