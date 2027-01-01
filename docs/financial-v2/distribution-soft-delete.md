# Arsip administratif Penyaluran ZISWAF

Semua status operasional dan finansial dapat diarsipkan tanpa reversal. Pengarsipan hanya mengisi deleted_at; pemulihan mengosongkan deleted_at. Status finansial, realisasi, nama, periode, penerima, jurnal, ledger, transaksi dan audit lama tidak diubah. Tidak ada automatic reversal atau pembuatan transaksi saat membuat ulang penyaluran.

## Daftar dan tindakan

Filter archive=active (default), archived, all mengatur scope daftar. Data arsip memiliki tombol Pulihkan. Modal Hapus mempertahankan warna merah, nama program/periode, pertanyaan singkat, Batal dan Hapus Penyaluran; semua status dapat dikonfirmasi. Entity, program_id, archive dan page tervalidasi dipertahankan saat redirect.

Autentikasi dan CSRF mengikuti middleware modul existing. Backend mencari record menurut entity aktif; request milik entity lain ditolak. Soft delete, pemulihan dan create diserialisasi dengan lock entity dan dijalankan dalam transaksi database. Force delete tetap dilarang. Aktivitas dicatat pada distribution.deleted dan distribution.restored dengan actor dan entity.

## Periode aktif dan reservasi keuangan

Migration 2027_01_01_000002_scope_distribution_period_uniqueness_to_active_records mengganti unique periode lama dengan unique entity/program/rentang tanggal/active_period_guard. Guard generated bernilai 1 untuk aktif dan NULL untuk arsip. Arsip berulang tidak menghalangi UUID baru. Indeks program/deleted_at mempertahankan dukungan foreign key sebelum unique lama dilepas. Constraint unique realization_id tetap dipertahankan.

Validasi aplikasi hanya memeriksa overlap data aktif, dalam entity yang sama. Pemulihan yang bertabrakan ditolak dengan pesan jelas, tanpa menimpa data. Nama dan periode arsip tidak diganti.

Kandidat dan validasi penautan realisasi memakai withTrashed: realisasi yang dimiliki arsip tetap direservasi. Original dan arsip tidak dapat memakai transaksi yang sama dua kali. Transaksi baru yang benar-benar berbeda tetap memerlukan seluruh validasi Financial V2 yang sudah tersedia. Query laporan tetap membaca fakta historis, termasuk arsip; relasi sejarah dan detail internal laporan tetap dapat membaca record terarsip.

Migration sudah diterapkan pada database lokal mrj_prod_okt dan skema uji mrj_test_db, tanpa deployment produksi atau perubahan transaksi historis. Migration dapat melanjutkan kondisi parsial kolom/index yang sudah terbentuk. Database environment lain perlu migration ini sebelum aktivasi fitur.

## Berkas

- app/Domain/FinancialV2/DistributionService.php
- app/Domain/FinancialV2/DistributionRealizationLinkService.php
- app/Models/FinancialV2/Distribution.php
- app/Http/Controllers/FinancialV2/DistributionController.php
- resources/views/masjid/mrj/admin/financial-v2/distributions/index.blade.php
- resources/views/masjid/mrj/admin/financial-v2/distributions/links.blade.php
- routes/web.php
- database/migrations/2027_01_01_000002_scope_distribution_period_uniqueness_to_active_records.php
- tests/Feature/FinancialV2/DistributionArchiveTest.php
- tests/Feature/FinancialV2/DistributionSoftDeleteTest.php
- tests/Feature/FinancialV2/ZiswafDistributionTest.php

## Pengujian

Runner .codex-tmp/friday-test-bootstrap.php menggunakan mrj_test_db yang telah disiapkan dan rollback fixture setiap test. Tes utama arsip, akses internal dan laporan Jumat: 27 lulus, 254 assertion. Cakupan meliputi semua status, UUID baru, periode duplikat aktif, reservasi realisasi arsip, restore, konflik restore, filter dan redirect, akses lintas entity, audit, serta identitas seluruh snapshot keuangan dan laporan Jumat sebelum/sesudah arsip. Build Vite berhasil. Lint PHP dan whitespace diperiksa.

Log utama: storage/logs/distribution-archive.log. Log regresi gabungan: storage/logs/distribution-archive-full.log. Suite penyaluran lama memiliki tujuh kegagalan baseline yang sudah direproduksi pada kode awal dalam evaluasi sebelumnya (pesan status, label RT/RW, konfigurasi bukti payment, tampilan penautan dan jenis exception); tidak mengubah logika finansial untuk memaksakan kelulusan tes lama tersebut.


## Standar visibilitas global (audit lanjutan)

Ketentuan terbaru menggantikan penjelasan lama tentang pembacaan arsip: seluruh fitur operasional, termasuk rincian internal dan agregasi laporan, wajib mengecualikan arsip. Hanya total finansial posted ledger tetap dipertahankan. Arsip/pemulihan serta daftar archive/all membutuhkan SuperAdmin atau izin edit penyaluran ziswaf. Lihat archive-visibility-audit.md untuk inventaris lengkap dan pengecualian audit/keuangan.
