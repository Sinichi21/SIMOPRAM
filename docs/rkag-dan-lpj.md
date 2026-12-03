# RKAG dan LPJ Gugus Depan

## Hasil audit

| Area | Implementasi awal | Perubahan |
| --- | --- | --- |
| Program kerja | Gudep Program Planner menyimpan program tahunan, semester, dan mingguan. Rincian RKAG sudah tersedia di baris keuangan program tahunan. | RKAG dapat mengambil butir dari program tahunan atau semester dan menyimpan referensi program bersama versi anggaran. |
| Keuangan | Buku kas per Gudep mendukung saldo awal, draf, posting, tutup buku, rekonsiliasi, pembalikan, lampiran, anggaran per kategori, dan kegiatan opsional. | Akses dari kegiatan membuka buku kas dengan kegiatan terpilih. Sumber dana dan pembagian alokasi memakai transaksi yang sama. RKAG membaca realisasi posted setelah memperhitungkan pembalikan. |
| LPJ Keuangan | Arsip tahunan resmi dibuat setelah penutupan buku. | LPJ per kegiatan, bulan, semester, tahun pelajaran, atau rentang tanggal memiliki pengesahan, snapshot, revisi, dan ekspor sendiri. |
| LPJ Kegiatan | LPJ Latihan memiliki editor dan PDF sendiri. Data kegiatan, subkegiatan, registrasi, absensi, jurnal, dan penilaian tersedia. | Editor LPJ Kegiatan Khusus mengambil data kegiatan sekolah dan dapat merujuk LPJ Keuangan yang disahkan. |
| Persuratan dan akreditasi | PDF administratif sudah memakai layanan arsip dengan QR. | Ketiga dokumen baru menjadi arsip terbatas dan dapat ditautkan sebagai bukti akreditasi menurut lingkup Gudep dan tahun pelajaran. |

## Alur penggunaan

1. Buka **Keuangan → RKAG**. Pilih Gudep, tahun pelajaran, tahun anggaran, serta semester, golongan, atau formasi bila diperlukan. Tahun anggaran memakai kalender Januari–Desember secara terpisah dari tahun pelajaran.
2. Ambil butir dari program tahunan atau semester. Tambahkan rencana penerimaan, pengeluaran, dan rincian kebutuhan. Nilai rincian dihitung dari volume × frekuensi × harga satuan. Tautkan kegiatan aktual bila tersedia.
3. Simpan dan ajukan RKAG. Pemeriksa dapat menyetujui atau mengembalikan dengan catatan. Gunakan **Buat revisi** dengan alasan untuk mengubah versi yang sudah disetujui. Satu kegiatan dapat memiliki beberapa rincian pada satu RKAG yang disetujui untuk Gudep, tahun pelajaran, dan tahun anggaran yang sama.
4. Di **Kegiatan → Keuangan**, masukkan transaksi pada formulir buku kas. Jika perlu, bagi nominal ke beberapa kegiatan. Sisa nominal mengikuti kegiatan utama yang dipilih. Posting dan koreksi transaksi melalui buku kas.
5. Buka **LPJ Keuangan** dari buku kas dan pilih lingkup. Selesaikan draf transaksi dalam lingkup tersebut. Catat penjelasan bila ada peringatan atau laporan tanpa transaksi. Ajukan lalu sahkan. Perubahan sumber saat pemeriksaan memerlukan pengajuan ulang.
6. Buka **LPJ Kegiatan Khusus** dari kegiatan insidental. Pilih template, simpan narasi serta status setiap bagian, dan perbarui data sumber bila diperlukan. Pada bagian **Keuangan**, tautkan versi LPJ Keuangan yang disahkan atau catat alasan pengecualian. Ajukan setelah bagian wajib lengkap dan tinjau sebelum mengesahkan.
7. Gunakan **Pratinjau PDF** untuk memeriksa isi. **Terbitkan** pada versi yang disahkan mengarsipkan PDF dengan verifikasi SIMPRAM. Untuk koreksi, mulai versi baru dan ajukan kembali.

## Relasi dan akses

- RKAG merujuk sekolah, Gudep, tahun pelajaran, semester, golongan, dan formasi. Tabel gudep_rkag_revisions menyimpan rincian, status, dan arsip tiap versi.
- Tabel gudep_cash_allocations merujuk satu transaksi buku kas dan satu kegiatan. Nilai yang dialokasikan dipakai untuk pelaporan. Saldo buku kas tetap berasal dari transaksi.
- LPJ Keuangan merujuk Gudep, periode pelaporan, kegiatan jika relevan, versi sebelumnya, dan arsip PDF. Snapshot memuat rincian posted, pembalikan, saldo, serta referensi bukti.
- LPJ Kegiatan Khusus merujuk kegiatan tenant, Gudep, dan versi LPJ Keuangan bila ada. Template sekolah menyimpan susunan bagian. Narasi dan data sumber disimpan per laporan.
- Izin baru meliputi gudep.finance.rkag.approve, gudep.finance.lpj.approve, gudep.activity_lpj.approve, dan gudep.activity_lpj.templates.manage. Pada tenant existing, berikan izin baru kepada pemeriksa dan pengelola yang ditunjuk. Ekspor dan penerbitan memakai reports.export. Akses dan penyusunan memakai izin Keuangan atau Kegiatan yang sudah tersedia.

## Batas cakupan

Realisasi RKAG ditautkan ke kegiatan aktual. Pada LPJ per kegiatan, alokasi eksplisit dicocokkan dengan butir RKAG dan sisa pengeluaran ditampilkan sebagai belum dialokasikan. Peringatan penyerapan dapat diatur pada RKAG. Buku per rekening, uang muka, komitmen biaya, dan pemblokiran posting karena anggaran belum tersedia. Bukti JPEG/PNG yang memenuhi batas ukuran dan lolos pemeriksaan integritas dapat ditampilkan dalam PDF LPJ Keuangan. Format lainnya tersedia sebagai referensi. LPJ Kegiatan Khusus mencantumkan daftar berkas sumber. Penggabungan berkas PDF terpisah dan pelaporan untuk kegiatan umum lintas sekolah belum tersedia di editor ini. Template delegasi dapat digunakan untuk kegiatan yang tercatat dalam tenant.

## Komponen yang dilindungi

- LPJ Latihan memakai app/Livewire/Reports/Lpj.php, app/Http/Controllers/LpjReportController.php, app/Services/LpjReportService.php, app/Services/LpjPreflightService.php, resources/views/reports/lpj.blade.php, resources/views/livewire/reports/lpj.blade.php, resources/views/reports/pdf/lpj.blade.php, dan resources/views/reports/pdf/lpj/partials/.
- Form juri eksternal memakai ActivityJudgeController, ActivityJudgeService, serta view assessments/judge-form.blade.php dan assessments/judge-complete.blade.php. Tautan, masa berlaku token, penyimpanan draf, dan finalisasi mengikuti route juri yang sudah tersedia.
- Regresi kedua alur menggunakan LpjReportTest, LpjImagePreviewTest, dan ActivityJudgeTest. Arsip baru memakai layanan resmi yang sudah ada. Perubahan pada label arsip hanya menambah tiga jenis dokumen baru.

## Daftar perubahan sumber

| Kelompok | File |
| --- | --- |
| RKAG | app/Livewire/Administration/GudepRkag.php, app/Models/GudepRkag.php, app/Models/GudepRkagRevision.php, app/Services/GudepRkagService.php, app/Support/GudepRkagCalculator.php |
| Buku kas dan LPJ Keuangan | app/Livewire/Administration/GudepFinance.php, app/Livewire/Administration/GudepFinancialReports.php, app/Models/GudepCashEntry.php, app/Models/GudepCashAllocation.php, app/Models/GudepFinancialReport.php, app/Services/GudepFinancialReportService.php |
| LPJ Kegiatan Khusus | app/Livewire/Activities/GudepActivityReportEditor.php, app/Models/GudepActivityReport.php, app/Services/GudepActivityReportService.php |
| Integrasi | routes/web.php, app/Livewire/Administration/GudepAccreditationPortfolio.php, app/Models/ReportVerification.php, app/Notifications/GudepWorkflowNotice.php, app/Services/GudepWorkflowNotifications.php, database/seeders/RolePermissionSeeder.php |
| Tampilan | resources/views/livewire/activities/index.blade.php, gudep-activity-report-editor.blade.php pada folder yang sama, gudep-finance.blade.php, gudep-rkag.blade.php, gudep-financial-reports.blade.php pada folder livewire/administration |
| Ekspor | resources/views/exports/reports/gudep-finance-data.blade.php, gudep-rkag.blade.php, gudep-rkag-preview.blade.php, gudep-financial-report.blade.php, gudep-activity-report.blade.php, gudep-report-preview.blade.php dan partials/gudep-activity-source.blade.php pada folder reports/pdf/administration |
| Data pengujian | Factory dan seeder GudepRkag, GudepRkagRevision, GudepFinancialReport, GudepActivityReport, GudepCashAllocation |
| Regresi baru | tests/Feature/GudepRkagWorkflowTest.php, tests/Feature/GudepFinancialReportTest.php, tests/Feature/GudepActivityReportTest.php |

### Migrasi baru pada database/migrations

1. 2026_12_02_132557_create_gudep_rkags_table.php
2. 2026_12_02_135302_create_gudep_financial_reports_table.php
3. 2026_12_02_140250_create_gudep_activity_reports_table.php
4. 2026_12_02_141151_create_gudep_cash_allocations_table.php

Migrasi menambah tabel dan kolom serta mempertahankan baris historis. Pada evaluasi ini migrasi dijalankan pada database uji SQLite. Pemeriksaan SQL MySQL memakai mode pretend.
