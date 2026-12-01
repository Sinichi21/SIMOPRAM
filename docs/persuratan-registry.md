# Registry Dokumen Terbit SIMPRAM

## Audit dan cakupan implementasi

Audit dilakukan pada branch `feat/multi-tenant-blog-cms` dengan working tree awal bersih. Aplikasi memakai Laravel 13.30.1, Livewire 4.4.3, Flux 2.18.0, dan Tailwind CSS 4. Registry memakai `ReportVerification`, `ExternalDocumentRegistry`, `OfficialDocumentPublisher`, dan `LetterNumberService`. `DocumentBatch` menangani penerbitan individual dan kolektif. `document_recipient_links` menyediakan relasi ke identitas People, Student, atau Coach. `DocumentSignatoryService` menyediakan pilihan konfigurasi, anggota, dan manual.

| Area | Kondisi |
| --- | --- |
| Registrasi dan reservasi | Registrasi eksternal dapat diterbitkan tanpa arsip. Reservasi mengalokasikan nomor dan menyediakan QR yang sama ketika diterbitkan. |
| Penerima dan penandatangan | Selector yang dipakai registrasi dan batch mempertahankan pilihan saat filter berubah. Pencarian menerima nama profil dan nama People. Pilihan penandatangan yang sudah tersedia disimpan dalam snapshot. |
| Batch dan ekspor | Batas transaksi batch sekarang 100 penerima. CSV, XLSX, dan ZIP QR tetap melalui ekspor yang sudah tersedia. Batch masih diproses sinkron. |
| Dokumen Saya | Siswa dapat melihat registrasi terbit yang terhubung dengan identitasnya, termasuk saat arsip belum tersedia. Akses arsip registrasi mensyaratkan klasifikasi Biasa, status valid, dan satu penerima terdaftar. |
| Revisi dan keberlakuan | Beberapa penerbit internal memiliki rekam revisi atau penggantian. Model tersebut belum menyediakan revisi administratif bernomor tetap, validitas kumulatif, atau validitas individu. |
| Verifikasi dan berbagi | QR publik memakai rute `reports.verify` dan tetap membuka dokumen lama. Alasan pencabutan tersimpan untuk administrasi. Kredensial verifikasi individu dan tautan berbagi belum tersedia. |
| Notifikasi | Penerbitan eksternal menulis pesan ke inbox anggota yang berhak. Navbar dan inbox mendukung polling serta integrasi Echo/Reverb. Matriks event dokumen lainnya masih terbuka. |

## Penggunaan

1. Admin membuka Dokumen Terbit, memilih registrasi eksternal atau penerbitan massal, lalu mengisi informasi dokumen.
2. Cari anggota berdasarkan nama profil atau nama People. Pilih anggota dari hasil pencarian atau tambahkan nama eksternal. Pada batch individual, setiap penerima mendapat dokumen dan nomor sendiri. Pada mode kolektif, daftar penerima tersimpan pada satu dokumen.
3. Pilih penandatangan, periksa data, lalu reservasi atau terbitkan. QR reservasi menunjukkan bahwa dokumen belum resmi terbit. Saat reservasi diterbitkan, nomor dan URL verifikasi tetap sama.
4. Siswa masuk ke Dokumen Saya untuk memeriksa registrasi terbit miliknya. Pengunduhan arsip registrasi kolektif melalui akun siswa dibatasi untuk melindungi informasi penerima lain. Pembina menggunakan Dokumen Terbit jika memiliki izin administrasi yang berlaku.

## Keamanan dan kompatibilitas

Operasi registry menggunakan sekolah aktif dan izin `report_verifications.view` serta `report_verifications.manage`. Akses siswa memakai sekolah profil siswa dan identitas penerima pada registry. Dokumen lama tetap dicari melalui metadata kepemilikan dan arsip yang sudah dipakai sebelumnya. Perubahan ini memakai tabel, izin, rute, dan kode QR yang tersedia. Tidak ada migrasi, backfill, atau domain event baru.

## Urutan pekerjaan tersisa

1. Tetapkan identitas induk versi pada registry dengan migrasi aditif. Pertahankan rute QR, nomor, snapshot, dan status historis. Gunakan status distribusi tidak diketahui saat bukti distribusi tidak tersedia.
2. Implementasikan kebijakan dan approval revisi, validitas kumulatif dan per penerima, pencabutan lintas versi, serta perubahan batch pascaterbit dalam transaksi yang konsisten.
3. Tambahkan kredensial privat dengan hash, batas waktu, pencabutan, rate limit, dan respons minimal. Hubungkan arsip per versi, permintaan dokumen, akses pembina atau wali yang berwenang, penghargaan, serta ekspor per versi.
4. Persist notifikasi per penerima dengan kunci idempotensi setelah transaksi bisnis berhasil. Bangun inbox dan polling sebelum mengaktifkan broadcast privat. Payload realtime cukup memicu sinkronisasi inbox.
5. Uji MySQL, akses antar sekolah, concurrency, browser, dan delivery aktual dua sesi. Verifikasi kapasitas VPS sebelum pekerjaan Reverb, WSS, reverse proxy, process manager, atau perubahan queue worker.

## Deployment dan rollback

Di staging, uji daftar penerima pada basis data yang digunakan, penerbitan 100 dokumen, QR reservasi, akses Dokumen Saya, dan kinerja transaksi sebelum rollout. Dokumen yang sempat terbit tetap memiliki nomor dan kode yang tersimpan. Penerbitan batch dibatasi 100 per transaksi sampai ada pemrosesan antrean dengan status per item. Migrasi indeks, variabel lingkungan, dan proses deployment notifikasi dijelaskan dalam [panduan infrastruktur notifikasi](notifikasi-infrastruktur.md).

## Verifikasi lokal

Suite regresi persuratan lulus 59 tes dengan 400 asersi, termasuk interaksi Livewire, keluaran verifikasi HTTP, identitas lintas sekolah, dan penerbitan batch 100 dokumen. Pint dan `git diff --check` lulus. Pengujian browser, MySQL serentak, dan pengiriman WebSocket belum dilakukan.
