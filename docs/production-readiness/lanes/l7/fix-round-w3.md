# L7: putaran perbaikan review wave 3

Menutup tiga temuan CHANGES NEEDED dari review independen `reviews/l7-w3.md` (hub) atas head `1222b42`. Setiap temuan punya tes yang gagal tanpa perbaikannya; output merah dan hijau ada di [bukti 24](evidence/24-w3-fix-round.txt).

| Commit | Defect | Perubahan | Tes yang gagal tanpa perbaikan |
|---|---|---|---|
| `1fe7393` | D-L7-006 | `CsaSettings` tidak lagi menyimpan baris pengaturan di cache bersama `csa:settings:v1`. Memo per request/job dari binding scoped tetap ada, jadi tiap request atau job membaca `sh_settings` sekali. | `CsaSyncFlowTest::test_a_staff_save_that_lands_while_a_worker_reads_the_settings_reaches_the_next_job`: simpan PPN 12 tepat setelah job pertama membaca baris (hook `QueryExecuted`). Sebelum: `[11, 11]`, sesudah: `[11, 12]`. |
| `1b6bc37` | D-L7-001 | `order_id` notifikasi dibandingkan strict (`=== (int) $order->id`), tanpa cast nilai tersimpan. Tes negatif `komerce:uat` mengosongkan `komerce.uat.backup_disk`, `db_backup_path`, dan mengarahkan storage ke direktori kosong. | Producer mutan `"1x"`: helper lama lulus, helper baru gagal 5 tes. `BACKUP_DISK=review-fixture` di PostgreSQL: sebelum gagal (`PASS` bukan `PARTIAL`), sesudah lulus; juga dengan `DB_BACKUP_PATH` atau file di `storage/app/backups`. |
| `6efa638` | D-L7-003 | Hanya tes. Keputusan pemilik run: urutan id di kedua database, perubahan di SQLite diterima sebagai koreksi. Assertion kini menyebut paket lewat nomor resi. | Tanpa `orderBy('id')` di `SyncOrderShippingFromShipments::sync()`: diharapkan `AWB-PG-1`, aktual `AWB-PG-2`, di SQLite dan PostgreSQL. |

Suite penuh di `6efa638`: SQLite 1445/1445 lulus; PostgreSQL 17 1444 lulus, 1 skip (`StandaloneAuditFixesTest`, cek pragma khusus SQLite).

**Catatan deploy D-L7-006.** Setelah rilis, key `csa:settings:v1` yang tersisa di Redis kedaluwarsa dalam sepuluh menit dan tidak dibaca kode baru. Worker lama yang masih hidup tetap membacanya; ganti semua worker sekaligus seperti aturan rilis yang ada.

**Di luar cakupan.** Gate monitoring di tes negatif yang sama masih membaca lingkungan. `SENTRY_LARAVEL_DSN` saja tidak mengubah hasil; bersama `NIGHTWATCH_ENABLED=true` gate menjadi `PARTIAL` dan tes gagal. Arahnya aman: gagal, bukan lulus palsu (diukur di SQLite).
