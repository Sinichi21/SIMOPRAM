# Blog Global dan Blog Sekolah SIMPRAM

CMS menyimpan artikel global dan artikel sekolah di tabel yang sama. Artikel sekolah yang lolos moderasi masuk ke feed global dengan URL sekolah sebagai kanonis. Editor Tiptap, uploader Livewire, navigasi modular, ActivityLogger, role Spatie, dan Laravel Notifications dipakai bersama fitur SIMPRAM yang sudah ada. Repositori memakai Laravel 13.30.1, Livewire 4.4.3, Flux 2.18.0, dan Tiptap 3.35.1.

## ERD

```mermaid
erDiagram
    SCHOOLS o|--o{ BLOG_POSTS : owns
    SCHOOLS o|--o{ BLOG_TERMS : owns
    SCHOOLS o|--o| BLOG_SETTINGS : configures
    USERS o|--o{ BLOG_POSTS : authors
    BLOG_TERMS o|--o{ BLOG_POSTS : categorizes
    BLOG_POSTS ||--o{ BLOG_POST_TAG : has
    BLOG_TERMS ||--o{ BLOG_POST_TAG : tags
    BLOG_POSTS ||--o{ BLOG_PUBLICATIONS : moderation_history
    USERS o|--o{ BLOG_PUBLICATIONS : requests_or_reviews
    USERS ||--o{ NOTIFICATIONS : receives
    BLOG_POSTS {
        bigint school_id FK
        bigint scope_key
        string slug
        string status
        timestamp published_at
        int revision
        json inline_media
    }
    BLOG_PUBLICATIONS {
        bigint blog_post_id FK
        string kind
        string status
        int revision
        int active_slot
    }
```

Migration `2026_11_28_195028_create_blog_cms_tables.php` menambah tabel di atas. Nilai `scope_key` adalah ID sekolah atau 0 untuk SIMPRAM. Keunikan slug memakai scope tersebut, termasuk pada artikel global dengan `school_id` null. FK sekolah memakai restrict agar penghapusan sekolah tidak memindahkan artikel ke scope global. Media gambar menyimpan path privat pada record artikel. Histori moderasi menyimpan revisi dan catatan, sedangkan isi artikel memakai versi aktif.

## Izin dan alur

| Pengguna | Akses |
|---|---|
| Pengunjung | Daftar, detail, dan media artikel yang layak tampil secara publik |
| Admin Sekolah | Permission `blog.*` yang tercantum di `config/blog.php` untuk sekolah aktifnya. Publikasi sekolah langsung tersedia setelah pengguna berizin menerbitkan |
| Pengguna tenant yang diberi izin | Akses per tindakan, termasuk `view`, `create`, `update`, `publish`, `unpublish`, `archive`, `delete`, pengaturan, klasifikasi, pengajuan, dan pembatalan |
| Super Admin | Kelola artikel global, buka pratinjau artikel sekolah, review dan kurasi, cabut dari feed global, serta atur featured global. Kelola artikel sekolah melalui ruang kerja sekolah aktif |

Policy memeriksa akun aktif, sekolah aktif, dan keanggotaan aktif sebelum izin tenant. Pemilikan artikel ditentukan server. Operasi global memakai verifikasi Super Admin yang eksplisit.

Draft dapat dipratinjau dengan autentikasi. Jadwal memakai waktu aplikasi dan diperiksa langsung oleh kueri publik. Artikel yang sudah melewati jadwal tampil sebagai terbit. Pengajuan dan kurasi harus merujuk artikel sekolah yang sedang terbit. Transaksi mengunci artikel dan indeks unik menjamin satu slot aktif untuk status menunggu atau disetujui. Histori mencatat penolakan, pembatalan, pencabutan, dan review ulang.

Perubahan judul, slug, isi, gambar utama, caption, ringkasan, kategori, atau metadata SEO menaikkan revisi dan mengakhiri persetujuan lama. Penarikan, arsip, dan penghapusan juga menutup slot global. Feed global memeriksa revisi aktif dan kelayakan publik di setiap permintaan. Kurasi langsung segera menyetujui revisi yang ditinjau dan menyelesaikan pengajuan yang masih menunggu dalam transaksi yang sama.

## Rute dan media

| Rute | Fungsi |
|---|---|
| `/blog`, `/blog/{post}` | Feed gabungan dan detail artikel SIMPRAM |
| `/s/blog/{school}`, `/s/blog/{school}/{post}` | Feed dan detail sekolah |
| `/blog/kategori/{term}`, `/blog/tag/{term}` | Filter klasifikasi SIMPRAM |
| `/s/blog/{school}/kategori/{term}`, `/s/blog/{school}/tag/{term}` | Filter klasifikasi sekolah |
| `/s/b/{school}/{post?}` | Redirect permanen ke URL kanonis |
| `/blog/media/{post}/{image?}` | Media publik setelah pemeriksaan status artikel |
| `/pengelolaan/blog`, `/admin/blog` | CMS sekolah dan global |
| `/pengelolaan/blog/{post}/preview`, `/pengelolaan/blog/{post}/gambar/{image?}` | Pratinjau dan media berizin |

Kartu artikel, daftar, dan detail memakai layout publik SIMPRAM. Setiap landing page membatasi jumlah kartu di kueri menjadi enam atau batas yang lebih rendah dari pengaturan. Urutan feed global memakai featured, waktu persetujuan atau publikasi, lalu ID.

Tiptap menyimpan HTML yang disanitasi. Gambar utama dan gambar isi memakai uploader Livewire dengan validasi MIME, ukuran, dimensi, dan teks alternatif. Gambar isi punya penanda paragraf yang dapat dipindahkan di editor. Pratinjau dan detail mengubah penanda menjadi gambar dan caption. URL gambar dibentuk server dan hanya merujuk media artikel sendiri. Menghapus penanda lalu menyimpan artikel membersihkan file yang tidak terpakai setelah transaksi. Gambar artikel yang dihapus lunak dipertahankan untuk kebutuhan arsip.

Metadata detail memuat kanonis, Open Graph, Twitter Card, dan BlogPosting. Pratinjau memakai noindex dan no-store. Repositori belum memiliki sitemap bersama. Perubahan slug menghasilkan URL baru tanpa redirect historis.

## Deployment dan uji manual

1. Jalankan build frontend dan migration Laravel melalui prosedur deployment SIMPRAM. Migration juga mendaftarkan izin tenant dan memberikannya pada role Admin Sekolah yang sudah ada.
2. Pastikan disk `local` tersedia untuk proses web. Media blog diakses lewat controller dan tidak memerlukan publikasi direktori disk privat. Jadwal tidak memerlukan worker tambahan.
3. Buat artikel sekolah dengan editor, unggah gambar, dan periksa pratinjau saat masih draft. Verifikasi gambar tidak dapat dibuka tanpa izin sebelum publikasi.
4. Terbitkan lokal, ajukan ke Blog Global, lalu review sebagai Super Admin. Buka artikel dari feed global dan periksa URL kanonis masih milik sekolah.
5. Ubah isi, periksa feed global berhenti menampilkannya, lalu kurasi revisi terbaru. Cabut publikasi global dan pastikan detail sekolah masih tersedia.
6. Uji akun sekolah lain, batas enam kartu, pencarian, filter, penjadwalan, notifikasi, dan tampilan mobile.
