---
name: store-release
description: Siapkan dan kirim aplikasi mobile OceanMall (mobile/) ke App Store dan Google Play. Pakai saat diminta rilis, build toko, naik versi, ambil atau perbarui screenshot toko, isi listing, atau cek apa yang masih kurang sebelum submit.
---

# Rilis OceanMall ke App Store dan Google Play

Sumber kebenaran ada di repo, jangan diulang dari ingatan:

- `mobile/store/README.md`: blocker, checklist console (App Store Connect + Play Console), checklist QA rilis.
- `mobile/store/listing-id.md`: teks listing bahasa Indonesia. `mobile/store/review-notes.md`: catatan reviewer dan
  pemetaan App Privacy / Data safety.
- `mobile/README.md#rilis-ke-store`: aturan `app.json` vs native, naik versi, verifikasi prebuild.

Identitas: bundle ID / package `id.co.oceanspace.mall`, nama `OceanMall`, iPhone saja, Android target SDK 36.

## Aturan yang tidak boleh dilanggar

- **Jangan pernah** `npx expo prebuild --clean` di `mobile/`. `ios/` dan `android/` di-commit; ubah `app.json` lalu
  cerminkan kuncinya ke native dengan tangan (tabel di `mobile/README.md`).
- Build toko ditandatangani EAS. Jangan ubah `signingConfigs`; `bundleRelease` lokal memakai kunci debug dan tidak bisa
  diunggah.
- Jangan melemahkan gerbang di `metro.config.js` (https, kontak dukungan, teks hukum). Kalau build gagal di sana,
  perbaiki isiannya, bukan gerbangnya.
- Isian bertanda `TODO(owner)` adalah keputusan pemilik (teks hukum, kontak, akun demo, akun developer). Laporkan, jangan
  mengarang isinya.
- Jangan commit `play-service-account.json`, `.p8`, `.jks`, atau kredensial apa pun.

## 1. Preflight: apa yang masih kurang

Jalankan dan laporkan hasilnya sebagai daftar "siap / belum (pemilik)":

```bash
cd mobile
npm run check
grep -n '"draft"\|\[TODO' lib/legal-content.json | head
grep -n 'EXPO_PUBLIC_' .env.production
grep -n 'CHANGE-ME' eas.json
grep -rn 'TODO(' store/ | wc -l
ls store/screenshots/ios store/screenshots/android
```

Lalu buka tabel status di `mobile/store/README.md` dan sebutkan baris yang masih `Belum`.

## 2. Naik versi

Rilis berikutnya: ubah `version` di **empat** tempat sekaligus: `app.json`, `package.json`,
`ios/OceanMall/Info.plist` (`CFBundleShortVersionString`), `android/app/build.gradle` (`versionName`). `buildNumber` /
`versionCode` dinaikkan EAS (`appVersionSource: remote`). Tambahkan "What's New" di `store/listing-id.md`.

## 3. Screenshot toko

Ukuran: App Store iPhone 6.9" 1320x2868 (simulator **iPhone 17 Pro Max**), Google Play 1080x1920 (AVD **Pixel_Small**,
9:16 supaya lolos aturan sisi terpanjang maksimal 2x sisi terpendek). Daftar layar dan headline ada di
`mobile/store/screenshots/captions.json`; nama file mentah harus sama dengan kuncinya.

1. Backend lokal berisi katalog: `php artisan serve --host=0.0.0.0 --port=8000` (preview `oceanmall-api`) dan Metro
   (preview `oceanmall-metro`).
2. Pasang app: `npx expo run:ios --no-bundler --device "iPhone 17 Pro Max"` dan `npx expo run:android --no-bundler`.
   Untuk layar keranjang, checkout, pesanan, dan akun, login dengan akun uji dari `mobile/TESTING.md`.
3. Rapikan status bar, lalu ambil tiap layar:

   ```bash
   xcrun simctl status_bar booted override --time 9:41 --batteryState discharging --batteryLevel 100 --cellularBars 4 --wifiBars 3
   xcrun simctl io booted screenshot --type=png store/screenshots/raw/ios/01-beranda.png

   adb shell settings put global sysui_demo_allowed 1
   adb shell am broadcast -a com.android.systemui.demo -e command enter
   adb shell am broadcast -a com.android.systemui.demo -e command clock -e hhmm 0941
   adb shell am broadcast -a com.android.systemui.demo -e command battery -e level 100 -e plugged false
   adb shell am broadcast -a com.android.systemui.demo -e command notifications -e visible false
   adb exec-out screencap -p > store/screenshots/raw/android/01-beranda.png
   ```

   Navigasi bisa lewat deep link: `xcrun simctl openurl booted oceanmall://product/<slug>`, `oceanmall://orders`,
   `oceanmall://order/<nomor>`, `oceanmall://account` (`simctl openurl` tidak memunculkan dialog konfirmasi).
   Satu akun hanya aktif di satu perangkat: ambil semua layar iOS dulu, baru Android (atau pakai akun berbeda).
   Layar 5 butuh pesanan berstatus dikirim dengan riwayat resi. Kalau harus menyiapkannya di data lokal, backup dulu
   (`sqlite3 database/database.sqlite ".backup <scratch>/db.sqlite"`) dan kembalikan dengan `.restore` setelah selesai.
   Pastikan disk punya ruang cukup (build Android butuh beberapa GB) sebelum mulai.
   Periksa tiap gambar mentah: tidak ada LogBox/peringatan dev, tidak ada harga promo yang akan kedaluwarsa, tidak ada
   data pribadi sungguhan.
4. Susun dengan headline: `npm run screenshots:compose` (macOS, `scripts/store-screenshots.swift`). Hasil di
   `store/screenshots/ios/` dan `store/screenshots/android/`, PNG RGB tanpa alpha. Lihat hasilnya sebelum dipakai.

Grafis non-screenshot (ikon Play 512, feature graphic 1024x500): `npm run assets:store`.

## 4. Build dan submit

Sekali saja di awal: `npm i -g eas-cli`, `eas login`, `eas init` (mengisi `extra.eas.projectId` di `app.json`),
`eas credentials -p ios` / `-p android`. Isi `ascAppId` dan `appleTeamId` di `eas.json`, simpan service account Play di
`mobile/play-service-account.json`.

```bash
cd mobile
eas build --profile preview --platform all          # build tester (APK + simulator iOS), teks hukum draf boleh
eas build --profile production --platform all       # build toko, semua gerbang aktif
eas submit --profile production --platform ios       # ke TestFlight
eas submit --profile production --platform android   # ke track internal
```

Play: AAB **pertama** wajib diunggah manual lewat Console (API tidak bisa membuat app baru); akun personal baru butuh
closed test 12 tester selama 14 hari sebelum produksi. Apple: uji di TestFlight internal dulu, lalu "Add for Review".

## 5. Setelah submit

Perbarui kolom Status di `mobile/store/README.md`, catat versi dan tanggal, dan pastikan moderator memantau
`/cpanel` > Reviews selama masa review.
