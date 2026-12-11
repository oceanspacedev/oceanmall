# L6: ISSUES

**13 PASS, 2 FAIL, 0 BLOCKED, 0 NOT TESTED.** Dua skenario kritis yang
gagal adalah **L6-11** (QR pengganti pada pesanan yang sudah di-refund) dan
**L6-14** (rekonsiliasi). Keduanya terkait D-L6-04. **L6 tidak memberikan
persetujuan rilis tanpa syarat.** Ini bukan kesimpulan bahwa semua penjualan
VA atau QRIS melalui Payment API gagal.

## Yang terbukti

- Dua checkout untuk satu unit menghasilkan satu penjualan dan stok akhir nol.
  Empat checkout dengan kupon berbatas dua menghasilkan dua penjualan serta
  dua penolakan bisnis. Dua kali submit dari satu keranjang hanya memesan
  satu kali. Transaksi diuji di PostgreSQL, bukan hanya SQLite.
- Dua konfirmasi untuk pembayaran yang sama menghasilkan satu capture.
  Untuk pembayaran yang menang sebelum pembatalan, stok tetap dipesan; untuk
  uang yang masuk sesudah pembatalan, satu sengketa tercatat dan stok kembali
  satu kali. Jejak L6-03 lama berisi HTTP 500 karena kesalahan sinkronisasi
  probe, dan tidak dihitung sebagai bukti lulus. Pengulangan yang diperbaiki
  menunjukkan kedua hasil yang diharapkan.
- **61 pesanan diperiksa, 8 `OPEN_CHARGE`.** Tujuh sudah ada pada snapshot
  sebelum L6-11; yang kedelapan adalah pesanan `ORD-20261211-000109`: satu
  capture Rp115.000, satu refund Rp115.000, lalu satu QR baru masih pending.
  Tidak ada bukti pelanggan melihat atau membayar QR pengganti ini. Ketiga
  pesanan baru dari pemeriksaan ulang bersih. Tidak ada riwayat yang dihapus
  demi memperoleh angka nol.
- Di salinan PostgreSQL khusus, pemeriksa mendeteksi **17/17** jenis selisih
  yang disengaja, termasuk refund yang tidak cocok dengan transaksi keuangan.
  SQLite lokal memiliki **nol** pesanan checkout yang masuk cakupan; hasil
  nol pelanggaran di sana bukan pembuktian finansial.
- PHPUnit penuh pada kode aplikasi akhir: **1.457/1.457**, **10.604 asersi**;
  kelompok regresi terarah: **64 tes, 382 asersi**. Lulusnya PHPUnit tidak
  membatalkan temuan PostgreSQL dan TLC.

## Verifikasi formal

TLA+ dan TLC 1.7.4 dipilih untuk mencoba semua urutan langkah dalam model
terbatas, bukan membuktikan semua eksekusi PHP. Batasnya satu pesanan, dua
tagihan atau dua bukti transfer, pengiriman ulang callback, satu pembatalan
staf, satu expiry, satu retry, satu fulfilment, dan hingga dua refund.
Dengan waktu refund tidak dibatasi:

| Jalur | Hasil |
|---|---|
| Komerce Payment API (VA/QRIS) | 11/11 aturan; 79.392 state berbeda |
| Transfer manual | 11/11 aturan; 3.600 state berbeda |
| QRISLY | 10/11; `NoChargeForClosedOrder` gagal. Pembayaran QR lama dan refund selesai saat QR baru masih diterbitkan |

Perintah utama **keluar 1**, sebagaimana mestinya ketika ada cacat. Kontrol
negatif **16/16**, dengan nama invariant diperiksa dari keluaran TLC mentah.
Diagram `evidence/qrisly-chart.mmd` dan `evidence/qrisly-statechart.txt`
menunjukkan jalur terpendek 10 langkah. Batas kedua pada alat gambar bukan
batas pencarian per-aturan TLC. Model tidak membuktikan saldo bank, nominal
refund, kelayakan setelah lease cache habis, kegagalan jaringan, atau
integrasi QRISLY yang sesungguhnya.

## Keputusan dan kepemilikan

Claude Opus 5.5 menyusun harness, model awal dan empat perbaikan. OpenAI
GPT-6.2 Astra meninjau diff itu dan mengonfirmasi tiga kegagalan tambahan:
respons 200 saat tagihan kedua belum terverifikasi (`45abe78`), sengketa
palsu pada capture yang sudah di-refund (`3bda2f1`), dan expiry lokal
yang dapat membatalkan pesanan yang telah lunas (`8a0ec3b`). Ketiganya
sudah diperbaiki di cabang L6 dan **tetap memerlukan review independen dari
induk**. Seluruh delapan temuan beserta tingkat dampak, bukti, tes dan SHA ada
di `defects.tsv`; tujuh diperbaiki, satu menunggu keputusan.

**Keputusan terbuka:** jangan mengaktifkan QRISLY sebelum pemilik menetapkan
kapan QR yang masih bisa dibayar boleh diganti. QRISLY berbeda dari QRIS
melalui Payment API; akun ini tidak dikonfigurasi untuk QRISLY. Seluruh
panggilan provider pada probe L6 disimulasikan di loopback. L6 tidak menguji
pengiriman webhook asli, layar pelanggan, UI staf, bank, maupun hasil gabungan
dengan perubahan L2/L3. Tidak ada push, deploy, perubahan konfigurasi
operator, atau penulisan ke register hub.

Detail serah-terima: `review.md`, `commands.md`, `scenarios.tsv`,
`questions.md`. Kode aplikasi akhir `8a0ec3b` di `qa/l6-integrity`.
