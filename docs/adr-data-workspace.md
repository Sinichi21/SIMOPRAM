# ADR · SIMPRAM Data Workspace

Keputusan diterapkan sebagai opt-in pada penilaian semester.

## Keputusan

Gunakan grid JavaScript internal, Alpine dari Livewire, dan kontrol Flux. Grid internal tidak menambah dependensi, biaya lisensi berulang, aset eksternal, atau kewajiban lisensi vendor baru. Kode grid masuk ke repositori SIMPRAM dan mengikuti ketentuan distribusi proyek.

Baseline lokal memakai PHP 8.3.16, Laravel 13.30.1, Livewire 4.4.3, Flux 2.18.0, Alpine 3.17.1 dari bundle Livewire, Tailwind CSS 4.3.3, Vite 8.2.2, dan Vite Plus 0.3.0.

| Kandidat | Evaluasi |
| --- | --- |
| AG Grid Community | Mendukung virtualisasi baris dan kolom, pemuatan bertahap dengan Infinite Row Model, serta grouped headers. Dokumentasi versi 36.3.0 menempatkan pemilihan rentang dan clipboard tabular pada Enterprise, sehingga kebutuhan ini memerlukan implementasi tambahan atau lisensi Enterprise. [Virtualisasi](https://www.ag-grid.com/javascript-data-grid/dom-virtualisation/) · [Infinite Row Model](https://www.ag-grid.com/javascript-data-grid/infinite-scrolling/) · [Grouped headers](https://www.ag-grid.com/javascript-data-grid/column-groups/) · [Pemilihan sel](https://www.ag-grid.com/javascript-data-grid/cell-selection/) · [Clipboard](https://www.ag-grid.com/javascript-data-grid/clipboard/) |
| Tabulator | Kandidat MIT untuk editor, seleksi rentang, clipboard, keyboard, kolom beku, dan styling. Integrasi perlu menguji kombinasi pemuatan jarak jauh, virtualisasi horizontal, pemulihan delta, dan lifecycle Livewire. Ukuran bundle kandidat tidak diukur. [Panduan editor dan clipboard](https://www.tabulator.info/blog/editable-table-javascript/) · [Modul](https://www.tabulator.info/docs/6.x/modules/) · [Keyboard](https://www.tabulator.info/docs/6.x/keybindings/) |
| Handsontable | Kandidat dengan UX spreadsheet dan JavaScript mandiri. Penggunaan produksi komersial memerlukan lisensi komersial. Kelayakan penggunaan nonkomersial bergantung pada ketentuan vendor. [Ketentuan kunci lisensi](https://handsontable.com/docs/javascript-data-grid/license-key/) |
| Grid internal | Jendela baris dan kolom, identitas beku, editor saat diperlukan, pemilihan rentang, TSV, isi ke bawah, undo/redo, dan mode gelap mengikuti tema SIMPRAM. Tim SIMPRAM memelihara interaksi keyboard, touch, aksesibilitas, dan pemuatan data. |

## Kontrak integrasi

- `resources/js/data-workspace.js` menerima kolom dengan kunci, label, dan lebar, serta fungsi `load`, `save`, dan `analyze`. Data modul memberikan ID baris, nilai per kolom, serta daftar kolom yang dapat diedit pada setiap baris.
- `Scores::workspaceRows` memfilter nama/NIS, kelas, dan golongan di server untuk data berjalan, lalu mengurutkan berdasarkan nama atau NIS dengan ID sebagai pemecah seri. Blok berisi 50 siswa dengan maksimum delapan blok di frontend. Livewire mengirim data sebagai hasil aksi renderless dan menyimpan konteks UI di snapshot.
- `Scores::workspaceSave` menerapkan maksimum 20 siswa per request, dengan transaksi dan hasil terpisah per siswa. Jalur mutasi bersama memakai `AutosaveChanges`, `AssessmentService`, `SemesterClosureService`, dan audit penilaian. Server menghitung ulang siswa yang berubah dan mengirim nilai resmi, termasuk nilai dari sumber otomatis.
- Antrean delta memakai debounce satu detik dan membatasi percobaan ulang dengan backoff. Data pemulihan mengikuti kunci autosave existing yang mencakup akun, sekolah, modul, dan konfigurasi. Konflik memerlukan keputusan eksplisit untuk memakai nilai terbaru dari server atau mengirim ulang nilai lokal.
- Livewire mengelola konfigurasi, deskripsi khusus, filter server, serta alur laporan. Alpine mengelola viewport dengan `wire:ignore`, editor, dan seleksi. Sheet Analisis memuat distribusi predikat saat dibuka. Snapshot yang terkunci memakai nilai dan komponen arsip, memerlukan izin laporan, dan hanya dapat dibaca.

## Hasil pengukuran lokal

| Fixture | Pengukuran | Tabel klasik | Workspace |
| --- | --- | ---: | ---: |
| 52 siswa, satu komponen, PHPUnit dengan SQLite | HTML awal tanpa kompresi | 250.048 B | 47.987 B |
| Fixture yang sama | JSON snapshot Livewire awal | 1.959 B | 512 B |
| Fixture yang sama | Query saat HTML awal | 15 | 10 |
| Fixture yang sama | Query blok pertama setelah HTML awal | — | 10 |
| Fixture yang sama | Waktu SQL untuk HTML awal pada satu pengukuran | 2,25 ms | 0,68 ms |
| Fixture yang sama | Waktu SQL blok pertama pada pengukuran yang sama | — | 1,11 ms |
| 5.000 siswa, 15 komponen, viewport fixture 1.440 px | Baris dan sel grid aktif saat awal | — | 13 / 117 |
| 5.000 siswa, 15 komponen, viewport fixture 390 px | Baris dan sel grid aktif saat awal | — | 13 / 39 |

Angka HTML diambil sebelum pemuatan blok pertama. Workspace menjalankan 20 query untuk HTML awal dan blok pertama pada fixture ini. Waktu SQL berasal dari satu pengukuran SQLite lokal. Fixture browser memakai data dummy dan callback penyimpanan tiruan, sehingga hitungan sel browser hanya mengukur DOM aktif. Profil query pada database target, latensi, memori, dan throttling end-to-end masih diperlukan.

## Rollout

Jalankan CI dan build Vite pada release normal. Gunakan **Input Nilai Siswa → Data Workspace** untuk pilot per sekolah dengan data uji sekolah tersebut. **Tabel Klasik** tersedia dari workspace. Jalankan alur ekspor, pratinjau, dan penguncian melalui halaman laporan dan semester existing. Rollback mengikuti prosedur release aplikasi. Implementasi ini tidak menambah migrasi.

Build Vite, platform check PHP 8.3, dan kompilasi cache Blade, rute, serta konfigurasi lulus secara lokal. Vite melaporkan ukuran chunk utama di atas ambang peringatan. Simulasi release lokal terhenti saat Windows menolak pembuatan symbolic link native. Validasi aktivasi atomik dan rollback tetap perlu dijalankan pada runner Linux.

Setelah pilot semester, hubungkan penyedia blok dari form penilaian kegiatan yang terotorisasi ke kontrak grid. Definisikan sheet dari form yang tersedia dan pertahankan agregasi rekap serta peringkat di service kegiatan. Editor di fixture dan modul semester saat ini menangani nilai desimal. Preferensi lebar disimpan per akun, sekolah, dan konfigurasi di browser. Tipe modul tambahan dan interaksi touch lanjutan masih perlu implementasi.

## File dan pengujian

Suite PHP paralel mencatat 1.206 lulus dan 3 dilewati. Empat pengujian Node dan Chrome lulus, termasuk fixture desktop dan ponsel, edit saat request aktif, konflik, dan pemulihan offline.

| Area | File |
| --- | --- |
| Penyedia data dan mutasi semester | `app/Livewire/Assessments/Scores.php` |
| Shell workspace dan akses opt-in | `resources/views/livewire/assessments/scores-workspace.blade.php`, `resources/views/livewire/assessments/scores.blade.php` |
| Grid dan stylesheet | `resources/js/data-workspace.js`, `resources/css/data-workspace.css` |
| Entrypoint Vite existing | `resources/js/app.js`, `resources/css/app.css` |
| Regresi PHP dan fixture Chrome | `tests/Feature/ActivityAssessmentMemberSyncTest.php`, `tests/Feature/data-workspace.browser.test.js` |

Gunakan `SIMPRAM_WORKSPACE_METRICS=1` pada pengujian terkait untuk mencetak pengukuran fixture. Pengujian Chrome dapat memakai `AUTOSAVE_CHROME` untuk lokasi executable dan `SIMPRAM_WORKSPACE_SCREENSHOTS` untuk direktori hasil screenshot lokal. Screenshot fixture menunjukkan grid dengan data dummy setelah pengujian scroll, edit, dan perpindahan sheet.
