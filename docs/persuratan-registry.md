# Registry Dokumen Terbit SIMPRAM

## Audit dan cakupan implementasi

Audit dilakukan pada branch `feat/multi-tenant-blog-cms` dengan working tree awal bersih. Aplikasi memakai Laravel 13.30.1, Livewire 4.4.3, Flux 2.18.0, dan Tailwind CSS 4. Registry memakai `ReportVerification`, `ExternalDocumentRegistry`, `OfficialDocumentPublisher`, dan `LetterNumberService`. `DocumentBatch` menangani penerbitan individual dan kolektif. `document_recipient_links` menyediakan relasi ke identitas People, Student, atau Coach. `DocumentSignatoryService` menyediakan pilihan konfigurasi, anggota, dan manual.

| Area | Kondisi |
| --- | --- |
| Registrasi dan reservasi | Registrasi eksternal dapat diterbitkan tanpa arsip. Reservasi mengalokasikan nomor dan menyediakan QR yang sama ketika diterbitkan. |
| Penerima dan penandatangan | Selector yang dipakai registrasi dan batch mempertahankan pilihan saat filter berubah. Pencarian menerima nama profil dan nama People. Pilihan penandatangan yang sudah tersedia disimpan dalam snapshot. |
| Batch dan ekspor | Batas transaksi batch sekarang 100 penerima. CSV, XLSX, dan ZIP QR tetap melalui ekspor yang sudah tersedia. Batch masih diproses sinkron. |
| Dokumen Saya | Siswa dapat melihat registrasi terbit yang terhubung dengan identitasnya, termasuk saat arsip belum tersedia. Akses arsip registrasi mensyaratkan klasifikasi Biasa, status valid, dan satu penerima terdaftar. |
| Revisi dan keberlakuan | Registry eksternal memakai baris induk dan snapshot versi bernomor tetap. Revisi mendukung perubahan judul, koreksi nama penerima terdaftar, serta penambahan dan pengurangan penerima kolektif. Approval dilakukan oleh super admin lain dan publikasi langsung efektif. |
| Verifikasi dan berbagi | QR lama tetap memakai URL sebelumnya. Setiap versi terbit mempunyai kode baru. Masa berlaku tautan privat dapat dipilih dan tautan dapat dicabut per penerima serta versi. |
| Notifikasi | Inbox menerima penerbitan eksternal, pengajuan dan keputusan revisi, perubahan daftar penerima, serta pencabutan. Navbar dan inbox mendukung polling serta integrasi Echo/Reverb. |

## Penggunaan

1. Admin membuka Dokumen Terbit, memilih registrasi eksternal atau penerbitan massal, lalu mengisi informasi dokumen.
2. Cari anggota berdasarkan nama profil atau nama People. Pilih anggota dari hasil pencarian atau tambahkan nama eksternal. Pada batch individual, setiap penerima mendapat dokumen dan nomor sendiri. Pada mode kolektif, daftar penerima tersimpan pada satu dokumen.
3. Pilih penandatangan, periksa data, lalu reservasi atau terbitkan. QR reservasi menunjukkan bahwa dokumen belum resmi terbit. Saat reservasi diterbitkan, nomor dan URL verifikasi tetap sama.
4. Siswa masuk ke Dokumen Saya untuk memeriksa registrasi terbit miliknya. Pengunduhan arsip registrasi kolektif melalui akun siswa dibatasi untuk melindungi informasi penerima lain. Pembina menggunakan Dokumen Terbit jika memiliki izin administrasi yang berlaku.

## Keamanan dan kompatibilitas

Operasi registry menggunakan sekolah aktif dan izin `report_verifications.view` serta `report_verifications.manage`. Akses siswa memakai sekolah profil siswa dan identitas penerima pada registry. Dokumen lama tetap dicari melalui metadata kepemilikan dan arsip yang sudah dipakai sebelumnya. Tiga migrasi aditif menambah kolom revisi registry, tabel credential penerima, serta relasi dokumen pada catatan prestasi. Root eksternal lama tetap menjadi versi awal melalui struktur yang sudah ada, tanpa backfill.

## Revisi dan verifikasi

1. Di detail versi terbaru, ajukan revisi dengan alasan internal dan ringkasan publik. Super admin lain membuka pengajuan dari inbox atau riwayat versi. Saat disetujui, sistem memeriksa ulang versi dasar dalam transaksi dan menggunakan kembali nomor induk. Surat keputusan dan penetapan memerlukan proses penggantian di luar alur ini.
2. Penambahan penerima mempertahankan versi yang sudah berlaku. Pengurangan membatasi versi yang pernah mencantumkan penerima tersebut. Koreksi membuat snapshot yang mengandung kesalahan tidak berlaku. Penambahan kembali berlaku melalui versi baru. Pencabutan induk berlaku pada seluruh QR dalam seri.
3. Dari detail versi terbit, pilih penerima, tujuan, masa berlaku 24 jam, 3, 7, atau 30 hari, dan apakah nama ditampilkan. Credential 256 bit disimpan sebagai hash. Fragment tautan diisi ke formulir POST dan dihapus dari address bar sebelum pengiriman. Hasil dibatasi satu penerima dan satu versi, dengan `no-store`, `noindex`, dan `no-referrer`. Pencabutan tautan mencakup credential aktif untuk penerima pada versi yang dipilih.
4. Dari dokumen dalam batch individual terbit, masukkan identitas penerima tambahan untuk membuat satu nomor dan QR baru. Permintaan ulang untuk penerima yang sama memakai dokumen yang sudah tercatat. Pada batch kolektif, ubah keanggotaan lewat revisi. Ekspor batch memakai versi terbaru dari tiap dokumen.
5. Tautkan dokumen ke catatan prestasi atau TKK yang sudah ada melalui detail dokumen. Sistem memeriksa tenant dan kecocokan siswa atau pembina dengan snapshot penerima terbaru.

## Batasan

Kebijakan revisi saat ini diterapkan di backend dengan approval wajib. Pengaturan per jenis, override keberlakuan, revisi penandatangan atau tanggal, dan jadwal efektif masih terbuka. Perubahan batch memakai detail dokumen per item dan ekspor versi terkini. Ekspor khusus penerima tambahan dan operasi batch multi-item masih terbuka. Tautan privat hanya untuk penerima terdaftar dan memberikan status verifikasi. Pengujian MySQL serentak, browser, dan WSS dua sesi masih memerlukan staging.

## Refinement detail dokumen, revisi, dan pencetakan

Detail registry menampilkan ringkasan dan tab memakai Blade dan Flux yang sudah digunakan aplikasi. Form berbagi, arsip, pengelolaan kode, serta pencabutan tersedia melalui modal. Revisi menggunakan halaman Livewire terpisah. Penambahan batch individual dan pengaitan prestasi existing memakai halaman pencarian berpaginasi. Pengguna memilih nama atau catatan yang ditampilkan, sementara backend tetap memvalidasi identitas dan tenant.

Revisi gabungan memakai query kandidat registrasi eksternal untuk pencarian penambahan. Pengurangan dan koreksi dibatasi snapshot versi dasar. Satu pengajuan menerima penambahan, pengurangan, koreksi, dan perubahan judul. Sistem mempertahankan nomor serta aturan approval, stale-base lock, dan perlakuan versi historis yang sudah ada.

Kode Verifikasi Penerima (RVC) terdiri dari 12 karakter Crockford Base32 yang dihasilkan secara acak dan ditampilkan sebagai `XXXX-XXXX-XXXX`. Tabel `document_print_credentials` menyimpan nilai terenkripsi dan digest HMAC-SHA-256 yang diindeks dalam scope dokumen induk. Regenerasi menonaktifkan kode sebelumnya tanpa mengubah versi. Kunci aplikasi perlu dipertahankan atau dimigrasikan secara eksplisit sebelum rotasi kunci, karena digest lookup bergantung padanya. Akses cetak memakai izin existing `report_verifications.view`, `report_verifications.manage`, dan `reports.export`. RVC yang dicabut disimpan dalam riwayat. Token tautan berbagi tetap terpisah, dengan masa berlaku bawaan 24 jam.

Nomor dan URL QR memakai registry existing. Ekspor versi tertentu memakai `snapshot_checksum` SHA-256 yang sudah ada, dengan satu baris per penerima ber-RVC yang berlaku dalam versi tersebut. CSV memakai perlindungan formula injection dan XLSX mempertahankan nilai sebagai string. Reservasi baru membuat checksum melalui perhitungan existing dan mempertahankannya ketika diterbitkan. Hash historis dan hash arsip tidak dihitung ulang. Verifikasi manual menerima hash snapshot dan RVC bila hash hanya cocok dengan satu versi terbit. Lookup yang ambigu ditolak.

Gunakan **Tindakan lainnya → Tandai Sudah Diedarkan** pada versi yang diterbitkan dan masih berlaku, termasuk berlaku terbatas. Sistem menyimpan waktu konfirmasi dan mencatatnya pada audit versi tersebut. Konfirmasi ulang tidak mengganti waktu pertama. Versi baru dan versi lama tanpa catatan ditampilkan sebagai **Belum tercatat**. Catatan distribusi tidak mengubah validitas atau proses persetujuan.

RVC tersedia untuk penerima dengan identitas terdaftar yang stabil. Dokumen lama dapat menyiapkan kode dari tab penerima dengan tindakan eksplisit. Belum tersedia penerbitan RVC bagi penerima eksternal tanpa identitas stabil, pengelolaan RVC oleh pemilik atau wali, pembuatan prestasi baru dari dokumen, serta ekspor RVC lintas batch dan ZIP khusus cetak. Preview revisi menampilkan daftar perubahan dan ringkasan, dengan dampak validitas final dihitung saat approval. Simpan draft, analisis per versi sebelum approval, dan filter snapshot yang lebih rinci masih terbuka. Jalankan migrasi aditif pada staging sebelum menguji detail, pencetakan, dan QR historis.

## Deployment dan rollback

Di staging, uji daftar penerima pada basis data yang digunakan, penerbitan 100 dokumen, QR reservasi, akses Dokumen Saya, dan kinerja transaksi sebelum rollout. Dokumen yang sempat terbit tetap memiliki nomor dan kode yang tersimpan. Penerbitan batch dibatasi 100 per transaksi sampai ada pemrosesan antrean dengan status per item. Migrasi indeks, variabel lingkungan, dan proses deployment notifikasi dijelaskan dalam [panduan infrastruktur notifikasi](notifikasi-infrastruktur.md).

## Verifikasi lokal

Regresi persuratan pada pengembangan versi lulus 46 tes. Tes alur revisi mencakup QR historis, approval terpisah, pengajuan basi, validitas penerima setelah dikeluarkan dan ditambahkan kembali, batas scope serta kedaluwarsa credential, tautan inbox, ekspor batch, dan relasi prestasi. Pengujian browser, MySQL serentak, dan pengiriman WebSocket belum dilakukan.

Regresi refinement lulus 24 tes dengan 215 asersi. Build Vite, Pint, dan `git diff --check` lulus.
