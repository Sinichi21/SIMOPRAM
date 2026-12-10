# Kontrak deployment SIMPRAM

Acceptance memeriksa header DomPDF dan identitas release lewat probe HTTP loopback yang sama dengan health check deploy. Resolusi path cache dilakukan sebagai `www-data` karena `shared` bermode 2750. Fixture menguji bahwa akun OS yang tidak terkait gagal mengikuti symlink tersebut dan bahwa akun PHP-FPM serta deploy dapat menulis ke cache. Diagnostik menampilkan status HTTP, identitas release, dan path cache yang relevan tanpa mencetak seluruh respons.

DomPDF menggunakan `shared/storage/fonts` melalui symlink `storage` pada setiap release. Jalankan provisioning yang sama pada VPS lama agar direktori mendapat grup dan default ACL runtime. Preflight memeriksa akses tulis sebelum aktivasi. Probe FastCGI loopback merender PDF menggunakan DejaVu Sans dan memeriksa akses tulis font cache serta direktori sementara. Acceptance CI menjalankan probe pada setiap release dan setelah rollback.

## Audit dan riwayat

| Kategori | Bukti dan dampak |
| --- | --- |
| Infrastructure drift | Pada run GitHub Actions [47581182034](https://github.com/Sinichi21/SIMOPRAM/actions/runs/47581182034/job/145867649087), CI, SSH, dan pengiriman artefak lulus. Deploy berhenti sebelum aktivasi karena akun deploy tidak dapat membuat file di `shared/storage/app/private/journal-uploads`. Log masih menyebut tahap pemeriksaan release aktif ketika izin penyimpanan gagal. |
| Deployment defect | Workflow lama menggunakan `ssh-keyscan` dari jaringan yang sama dengan koneksi deploy. Pemeriksaan HTTP lama membuang body dan hanya menguji release baru sesudah aktivasi. Rollback hanya memulihkan symlink dan status HTTP. Workflow emergency memanggil jalur yang sama. |
| Configuration mismatch | Commit `ce561d8` memindahkan compiled Blade ke bootstrap cache per release. Nilai default lama dari `realpath()` dapat menjadi `false` saat direktori belum ada. Commit `1eae74c` mengganti fallback tersebut. Riwayat `c892206` juga berisi fallback origin staging ke hostname tetap. Deploy kini mewajibkan origin eksplisit. |
| Infrastructure drift dan persistence | Commit `044cbcd` menghapus perubahan izin rekursif deploy pada shared storage. Commit `4360029` mengabadikan jalur upload jurnal private, upload sementara Livewire, dan arsip jurnal public. Izin ketiga jalur menjadi bagian dari provisioning dan preflight. |
| Runtime failure | Kesalahan `tempnam(): file created in the system's temporary directory` terjadi ketika PHP gagal membuka lokasi target dan mencoba direktori sementara sistem. Cache yang hilang, salah release, atau tidak bisa ditulis dapat memicu gejala tersebut. Log terbaru membuktikan masalah izin shared storage, sedangkan pemicu spesifik setiap insiden Blade historis belum terkonfirmasi dari log. |
| Dependency mismatch | Lock mencatat Laravel 13.30.1, Livewire 4.4.3, Blaze 1.0.18, dan Reverb 1.14.0 pada saat audit. CI lama sudah lulus pada Linux untuk run di atas. Tidak ditemukan bukti perubahan dependency diperlukan. Cache Livewire mengikuti `view.compiled` dengan subdirektori `livewire`, dan Blaze membaca konfigurasi compiled view yang sama. |
| Application defect | Run gagal sebelum memuat kandidat melalui HTTP. Bukti run tersebut tidak menunjukkan kerusakan fitur bisnis. |

`scripts/deploy.sh` dan konfigurasi dalam `deploy/` adalah sumber yang digunakan oleh pipeline baru. File `deploy (1).sh` dan `nginx-simopram (1).conf` adalah salinan lama konfigurasi Nginx. Gunakan `php artisan view:diagnose --no-interaction` untuk diagnosis Blade.

## Pipeline

- **SIMOPRAM CI** menjalankan Composer dan npm dari lock file di Ubuntu 24.04, memeriksa platform PHP 8.3, menjalankan Pest dan pengujian deployment, membangun frontend, serta membuktikan discovery dan cache konfigurasi, route, dan Blade. CI menulis SHA Git dalam artefak, menghasilkan SHA-256, lalu menjalankan pengujian runtime terisolasi sebelum menerbitkan artefak qualified.
- **SIMOPRAM Deploy Staging** memverifikasi bahwa run CI lulus untuk HEAD `main` di repository yang sama, mengunduh artefak qualified, memverifikasi checksum, dan mengirim ke akun deploy dengan host key SSH yang sudah dipin. Jalankan lewat GitHub Actions dengan ID run CI. Setel repository variable `STAGING_AUTO_DEPLOY=1` setelah provisioning dan verifikasi staging jika deploy otomatis diinginkan. Workflow emergency memakai gerbang yang sama.
- VPS serialisasi deploy dengan `flock`. Release aktif diperiksa sebelum perubahan. Kandidat dibuat pada path final, package discovery dan cache dibangun, izin FPM diuji dengan `tempnam` dan atomic rename sebelum serta sesudah kompilasi. Migrasi yang telah disetujui berjalan sebelum smoke HTTP kandidat. Nginx membuka kandidat lewat listener loopback khusus dan skrip memeriksa identitas PHP serta static file yang benar.
- Aktivasi memakai rename symlink atomik. Nginx memakai `$realpath_root` agar PHP-FPM dan OPcache menerima path fisik release. Deployment biasa menggunakan worker dan Reverb baru lewat systemd. Reload FPM diperlukan saat konfigurasi pool, ekstensi, atau PHP sendiri berubah. Perlakukan perubahan itu sebagai provisioning.
- Setelah aktivasi, deploy memeriksa origin publik dan kandidat yang kini aktif. Probe mencakup bootstrap Laravel, MySQL, Redis, landing, login, dashboard dengan akun terbatas, navigasi, Livewire, byte aset Vite, dan kemampuan tulis storage/cache. Worker harus mengeksekusi job heartbeat yang mengembalikan ID release lewat Redis. Reverb harus menyelesaikan WebSocket upgrade dan mengirim frame Pusher. Proses menyimpan lima release terbaru dan melindungi release aktif serta pendahulu langsung.

## Provisioning Ubuntu

1. Siapkan VPS staging terpisah dengan Nginx, MySQL, Redis, PHP CLI/FPM 8.3, Composer 2, Python 3, ACL, dan util-linux. Samakan ekstensi CLI dan FPM sesuai lock file dan sertakan Redis serta MySQL. PHP-FPM menggunakan pool `www-data` dan socket `/run/php/php8.3-fpm.sock`. Reverb memakai loopback port 8080 dan pemeriksaan kandidat memakai 9083. Pastikan port dan nama unit tersedia.
2. Jalankan sekali sebagai administrator dari checkout yang ditinjau. Ulangi saat kontrak provisioning berubah.

   ```bash
   sudo env APP_DIR=/var/www/simopram DEPLOY_USER=simopram-deploy \
     SERVER_NAME=staging.example.com bash scripts/provision.sh
   ```

3. Untuk cutover VPS lama, ambil backup database dan `shared/storage`, lalu pastikan `current` adalah symlink ke release yang sehat di `releases/`. Validasi grup dan ACL direktori upload yang sudah ada. Provisioning menambahkan akses dan default ACL pada direktori runtime yang diketahui, termasuk `shared/storage/app/private/temporary-file-reviews`. Gunakan `namei -l` dan `getfacl -p` pada path yang dilaporkan gagal sebelum memperbaiki ACL entri lama yang terdampak. Uji listing dan tulis sebagai akun deploy dan `www-data`. Pertahankan direktori ini di private storage.
4. Isi `shared/.env` dari `deploy/env.staging.example` dengan kredensial staging, `APP_KEY` yang stabil, origin yang tepat, dan database/Redis khusus staging. Simpan file dengan mode 0640 dan grup `www-data`. Gunakan `DEPLOY_SMOKE_USER_ID` untuk akun khusus aktif tanpa role admin, membership, preferensi sekolah, atau kaitan ke identitas pengguna sungguhan. Dashboard dirender oleh kernel web melalui FastCGI loopback menggunakan identitas tetap ini. Probe tidak mengeluarkan body dashboard atau cookie autentikasi.
5. Pasang key deploy publik untuk akun terbatas dan konfirmasi host key server di luar jalur SSH pertama. Konfigurasi HTTPS pada virtual host staging dan gunakan blok front controller serta proxy Reverb dari `deploy/nginx-simopram.conf`. Provisioning menyisakan virtual host yang sudah ada agar konfigurasi sertifikat tidak tertimpa. Pastikan `/_deploy/` tidak diproksi dari sisi publik.
6. Isi environment GitHub `staging` dengan secrets `STAGING_SSH_HOST`, `STAGING_SSH_PORT`, `STAGING_SSH_USER`, `STAGING_SSH_PRIVATE_KEY`, `STAGING_SSH_KNOWN_HOSTS`, dan `STAGING_APP_DIR`. Isi variable `STAGING_HEALTH_BASE_URL` dengan origin staging. Untuk SSH nonstandar, entri known-hosts harus berformat `[hostname]:port`. Jangan daur ulang host atau database production.

## Filesystem

| Jalur | Kontrak |
| --- | --- |
| `incoming/` | Upload transient, privat untuk akun deploy. |
| `shared/.env` dan `shared/storage/` | Persisten. Penyimpanan publik dan privat, upload Livewire, sesi fallback, dan log tetap bertahan saat rilis berpindah. |
| `releases/<id>/bootstrap/cache` | Cache framework, Blade, Livewire, dan Blaze milik release. Marker `.release-revision` membuat Laravel memilih cache release bahkan jika direktorinya hilang. Preflight menciptakan direktori sebelum kompilasi dan memastikan konfigurasi cache menunjuk ke release yang benar. |
| `releases/<id>/public/storage` | Symlink ke unggahan publik milik shared storage. |
| `current` | Symlink atomik. SHA artefak dan SHA commit tersimpan dalam release. ID yang sama dan checksum yang sama pada release aktif dapat diperiksa ulang tanpa aktivasi. |

Artefak membawa dependency production dan hasil build Linux. Artefak tidak membawa `.env`, data runtime/storage, SQLite lokal, Vite hot file, atau cache yang sudah dikompilasi. GitHub-hosted Ubuntu membangun artefak dan menyediakan MySQL untuk pengujian penerimaan. [Referensi image runner](https://github.com/actions/runner-images/blob/main/images/ubuntu/Ubuntu2404-Readme.md)

## Migrasi dan recovery

- Setel `STAGING_MIGRATION_APPROVED_SHA` hanya untuk SHA commit yang telah ditinjau. Deploy awal dan setiap migrasi tertunda membutuhkan persetujuan tersebut. Tinjau kompatibilitas skema, payload queue, dan data yang ditulis oleh dua release bersebelahan. Jalankan perubahan aditif dahulu, migrasikan data dengan pekerjaan idempotent, lalu hapus skema lama setelah jendela rollback berakhir melalui prosedur terpisah.
- Kegagalan sebelum switch mempertahankan `current`. Kegagalan setelah switch mengembalikan release sebelumnya atau mencabut symlink jika ini release pertama, memulihkan proses runtime, dan menguji release yang dipulihkan. Workflow tetap gagal. Migrasi database tidak dibalik otomatis. Cutover pertama dari baseline lama hanya dapat memeriksa target rollback dengan probe HTTP baseline lama sampai release baru pertama lulus.
- Jika status rollback gagal atau host berhenti saat switch, hentikan deploy tambahan. Periksa target `current`, SHA release, log workflow, Nginx/PHP-FPM, dan `journalctl -u simopram-queue -u simopram-reverb`. Pegang lock deployment saat melakukan recovery. Pulihkan hanya release terakhir yang sehat dan kompatibel dengan skema sekarang, verifikasi hash dan storage link, lalu ganti symlink secara atomik dan restart kedua unit. Dari direktori fisik release, jalankan `bash scripts/http-health.sh "$PWD" <origin> active`, `php8.3 scripts/runtime-health.php reverb`, dan `php8.3 scripts/runtime-health.php queue "$(systemctl show --property=MainPID --value simopram-queue.service)"`.

### Audit worker dan migrasi dari database ke Redis

1. Periksa `systemctl show simopram-queue.service -p MainPID -p User -p Group -p WorkingDirectory -p FragmentPath -p DropInPaths`. Cocokkan PID dan direktori fisik proses dengan release aktif menggunakan `sudo readlink -e /proc/<PID>/cwd`. Periksa juga unit Reverb. Gunakan daftar proses dan cgroup PID untuk menemukan supervisor, unit, cron, atau sesi yang meluncurkan worker database lama.
2. Pastikan semua produsen (HTTP, scheduler, dan perintah CLI) memakai konfigurasi Redis yang disetujui. Periksa backlog database per nama antrean secara read-only, termasuk job tertunda dan reservasi, serta jumlah failed jobs. Biarkan worker database yang sudah diidentifikasi menyelesaikan backlog selama payload masih kompatibel. Konfirmasi backlog dan reservasi kosong setelah produsen pindah.
3. Hentikan dan nonaktifkan hanya unit atau entri supervisor yang menaungi worker lama setelah drain. Jika diluncurkan manual, verifikasi lagi identitas PID dan kirim SIGTERM ke PID itu agar job aktif selesai. Periksa proses pengganti, backlog kedua backend, dan heartbeat unit systemd sebelum melanjutkan. Simpan job gagal untuk ditinjau.

Setelah rollback heartbeat, simpan output probe dan log unit sebelum mencoba lagi. `wrong_release` menunjukkan ID serta SHA yang benar-benar dibaca worker. `wrong_worker` menunjukkan respons dari PID lain. `cache_response_missing` menunjukkan worker mengonfirmasi penulisan tetapi verifier tidak melihat key. Bandingkan nama koneksi, database efektif (termasuk override URL secara lokal), dan hash prefix pada diagnostik. `queue_timeout` berarti belum ada bukti eksekusi dalam 45 detik. `worker_response_timeout` berarti worker sudah mulai, tetapi belum menyelesaikan respons. Gunakan ID korelasi dan waktu probe untuk menyelaraskan log. Untuk Reverb, kegagalan yang pulih dicatat bersama nomor percobaan sukses. Kegagalan setelah lima percobaan menghentikan deployment.
- Bila kompatibilitas skema tidak dapat dipastikan, lakukan perbaikan maju atau pulihkan backup/PITR melalui prosedur database yang sudah disetujui. Validasi data dan layanan pada salinan terisolasi sebelum promosi.

## Bukti dan batas verifikasi

- `scripts/test-deploy.sh` menguji packaging, keamanan cache, kegagalan permission, smoke kandidat, perbedaan identitas, kegagalan worker dan rollback menggunakan fixture. Fixture Windows memakai symlink MSYS, dan simulasi disk/inode serta proses tidak menggantikan tes Linux.
- Job `deployment-acceptance` menjalankan tiga aktivasi berurutan, pengulangan artefak, perubahan Blade/Livewire/backend/frontend, persetujuan migrasi expand, penolakan akses tulis PHP-FPM, lock, HTTP 500 setelah switch, rollback queue, dan persistensi upload pada runner terisolasi. Hasil job tersebut diperlukan sebelum promosi.
- Negative test font cache mengharapkan HTTP 503 pada pemeriksaan release aktif karena probe DomPDF membaca cache bersama. Fixture menyimpan dan memulihkan ACL asli pada setiap hasil tes, memeriksa target `current`, dan mengulang render PDF setelah pemulihan.
- Risiko tersisa mencakup migrasi dengan lock MySQL panjang, kompatibilitas payload queue antar-release, kondisi VPS lama dengan ACL nested, proxy/TLS eksternal, serta penghentian paksa host di tengah deployment. Simpan backup, amati job terisolasi, dan lakukan verifikasi staging terhadap konfigurasi TLS dan riwayat data sebelum menyetujui production.
