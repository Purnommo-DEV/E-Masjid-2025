# Penghapusan penyaluran dengan soft delete

Aksi Hapus merah tersedia di samping Detail dan Edit periode pada desktop dan mobile. Modal native dialog menampilkan nama program/periode, penjelasan penyimpanan riwayat, tombol Batal, serta konfirmasi penghapusan. Untuk transaksi yang belum direversal, konfirmasi dinonaktifkan; backend tetap memvalidasi ulang database pada setiap DELETE.

## Aturan backend

- Mengikuti autentikasi modul Financial V2 yang sudah tersedia. Endpoint juga mensyaratkan user aktif dalam request, entity aktif, dan kecocokan entity penyaluran serta setiap realisasi/transaksi terkait. Tidak ada UUID entity atau role baru yang dihardcode.
- DRAFT hanya dapat dihapus bila tanpa realisasi maupun riwayat finansial terkait dan belum final. Draft yang masih menjadi sumber salinan tetap dilindungi oleh aturan lama.
- Penyaluran dengan transaksi finansial harus memiliki status transaksi dan realisasi REVERSED, jurnal asli posted, serta jurnal reversal posted dari transaksi reversal yang masih posted. Status saja tidak cukup.
- Seluruh realisasi asli/pengganti pada correction lineage diperiksa. Original REVERSED dengan replacement masih POSTED tetap ditolak.
- Pemeriksaan dan penghapusan memakai transaksi database serta row locks. Penghapusan kedua menghasilkan 404 tanpa duplikasi audit.

## Data yang dipertahankan

Migration hanya menambah kolom nullable `deleted_at` pada `financial_v2_distributions`. Penghapusan mengisi kolom tersebut, tidak menghapus penerima operasional atau master penerima, tidak mengubah realization, transaksi, jurnal, ledger, voucher, saldo, dan histori koreksi. Audit `distribution.deleted` memuat actor, entity, snapshot sebelum, serta penanda soft delete. Force delete model ditolak.

Daftar admin, pencarian edit dan pemilihan sumber salinan memakai scope aktif Eloquent sehingga penyaluran terhapus tidak muncul. Relasi riwayat tetap dapat membaca parent terhapus. Query laporan posted ledger/operasional yang sudah tersedia tetap membaca fakta asli. Rincian dari laporan Jumat tetap dapat dibaca melalui route internal yang menerima record soft-deleted, dengan middleware grant dan pemeriksaan scope laporan yang tetap berlaku.

Redirect DELETE mempertahankan entity, program_id dan page yang tervalidasi.

## Migration

`database/migrations/2027_01_01_000001_add_soft_deletes_to_financial_v2_distributions.php` sudah diterapkan pada database lokal `mrj_prod_okt` setelah pemeriksaan nama database dan environment. Skema test `mrj_test_db` juga disiapkan. Tidak ada penghapusan data aplikasi atau deployment produksi yang dilakukan. Environment lain memerlukan migration ini sebelum kode SoftDeletes diaktifkan.

## Pengujian

Menggunakan runner `.codex-tmp/friday-test-bootstrap.php` pada skema test yang telah disiapkan; semua fixture berada di transaksi test yang di-rollback.

- 23 tes fitur soft delete, laporan Jumat, dan akses internal lulus (201 assertion).
- 4 tes regresi penghapusan penyaluran lulus, meliputi draft, status stale/linked, lintas entity, guard model, audit dan referensi salinan.
- Pemeriksaan snapshot seluruh tabel transaksi, split, jurnal, journal lines, ledger, realisasi, counterparties dan distribution items sebelum/sesudah penghapusan menghasilkan data identik. Seluruh hasil report Jumat sebelum/sesudah juga identik.
- Suite gabungan: 55 lulus, 7 gagal (463 assertion). Ketujuh kegagalan juga direproduksi ketika model dan DistributionService asli dari HEAD dimuat melalui bootstrap baseline, meliputi ekspektasi pesan status, label kelompok RT/RW, validasi bukti payment, tampilan penautan dan jenis exception lintas entity. Tidak mengubah perilaku finansial untuk memaksa tes lama tersebut lulus.
- Build Vite, lint PHP, dan pemeriksaan whitespace dijalankan. Log: `storage/logs/distribution-delete-final.log`, `storage/logs/distribution-baseline.log`.
