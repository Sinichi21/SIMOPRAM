# Infrastruktur notifikasi SIMPRAM

## Kompatibilitas

Audit lokal memeriksa PHP CLI 8.3.16, Laravel 13.30.1, Livewire 4.4.3, Flux 2.18.0, dan Vite 8.2.2. Dry-run Composer memilih Reverb 1.14.0 dengan 13 paket baru, tanpa upgrade atau penghapusan paket. Lockfile PHP memuat Reverb 1.14.0. Lockfile JavaScript memuat Echo 2.6.3 dan Pusher JS 8.6.0. Node lokal 22.12.0 dapat menyelesaikan build, tetapi berada di bawah minimum 22.18.0 untuk jalur Node 22 yang dideklarasikan Vite Plus. Gunakan Node yang didukung untuk build deployment.

PHP-FPM dan ekstensi Redis tidak tersedia pada CLI Windows lokal. Konfigurasi Nginx repository menunjuk ke socket PHP-FPM 8.3. Queue aplikasi default menggunakan database, dan koneksi Redis tersedia sebagai opsi konfigurasi. Versi FPM aktual, Redis, status worker, dan kapasitas VPS memerlukan pemeriksaan di lingkungan tujuan. Composer melaporkan 65 advisory pada 15 paket dalam audit graph lokal. Tinjau dengan `composer audit` sebelum rollout.

## Mode dan penyimpanan

- `polling` menyediakan inbox database dan penghitung navbar yang melakukan refresh setiap 30 detik secara default. Livewire mengurangi polling tab latar belakang. Dropdown mengambil paling banyak lima item setelah dibuka dan inbox menggunakan 20 item per halaman.
- `realtime` memuat Echo saat diperlukan dan menerima sinyal dari private channel pengguna. Halaman tetap membaca database ketika dibuka dan menyinkronkan data saat channel berhasil berlangganan atau tersambung kembali.
- `hybrid` menjalankan polling terkontrol jika subscription belum sehat. Saat subscription sehat, timer hanya memeriksa status lokal. Tab tersembunyi dan kondisi offline menghentikan permintaan fallback.

Blog moderation dan penerbitan eksternal menulis notifikasi database di transaksi bisnis. Registrasi mengirim satu pesan ke setiap akun aktif yang memenuhi relasi identitas dan keanggotaan sekolah. Lock dan transisi status penerbitan mencegah pemrosesan ulang dokumen yang sudah berhasil. Notifikasi baru tidak dibuat untuk reservasi atau data historis. Index gabungan mencakup tipe penerima, ID penerima, dan `read_at`. Query inbox membatasi akun, sekolah aktif, dan pesan global milik akun tersebut.

Laravel membuat sinyal broadcast setelah commit melalui listener `NotificationSent`. Sinyal hanya meminta penyegaran, tanpa metadata dokumen. Retry broadcast tidak membuat baris inbox baru. Jika enqueue atau pengiriman gagal, baris inbox tetap tersedia. Job broadcast yang sempat masuk antrean dapat di-retry. Sinyal yang gagal masuk antrean dipulihkan melalui refresh, navigasi, atau reconnect. Inbox menerima pengajuan dan hasil approval revisi, versi baru, pengurangan penerima, dan pencabutan. Tautan pengajuan mengulangi pemeriksaan izin pada detail tujuan. Toast dan notifikasi khusus prestasi masih terbuka.

## Environment

Small VPS mulai dengan konfigurasi berikut.

```dotenv
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=90
NOTIFICATION_MODE=polling
NOTIFICATION_POLL_INTERVAL=30
BROADCAST_CONNECTION=null
```

Setelah staging lolos pengujian, konfigurasi hybrid dapat memakai satu instance Reverb.

```dotenv
NOTIFICATION_MODE=hybrid
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=<unique-environment-id>
REVERB_APP_KEY=<public-environment-key>
REVERB_APP_SECRET=<private-environment-secret>
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_ALLOWED_ORIGINS=simpram.example.org
REVERB_SCALING_ENABLED=false
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST=ws.simpram.example.org
VITE_REVERB_PORT=443
VITE_REVERB_SCHEME=https
```

Nilai `REVERB_HOST` di atas dipakai Laravel untuk mengirim sinyal dari server yang sama. Host `VITE_REVERB_HOST` dipakai browser melalui WSS. Build aset memakai variabel Vite lingkungan tujuan. Gunakan kredensial, hostname, origin aplikasi, dan cookie session terpisah untuk staging dan production. Otorisasi channel dipanggil pada origin aplikasi melalui `/broadcasting/auth`. Setelah perubahan environment, regenerasi cache konfigurasi, rebuild aset Vite, dan restart worker serta Reverb saat deployment staging.

## Queue dan process manager

Small VPS memakai satu worker. Prioritas antrean adalah `notifications,broadcasts,default,documents,exports,maintenance`. Medium VPS memakai satu worker untuk `notifications,broadcasts,default` dan satu worker untuk `documents,exports,maintenance`, serta satu Reverb instance. Saat ini sinyal WebSocket memakai `broadcasts`; penerbitan registry dan penyimpanan inbox berjalan dalam transaksi database. Antrean dokumen, ekspor, dan pemeliharaan disiapkan pada konfigurasi worker untuk job terkait ketika tersedia.

Contoh unit systemd untuk satu worker. Sesuaikan path dan akun layanan di staging.

```ini
[Unit]
Description=SIMPRAM queue
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/simopram/current
ExecStart=/usr/bin/php artisan queue:work --queue=notifications,broadcasts,default,documents,exports,maintenance --sleep=3 --tries=3 --timeout=60 --max-time=3600
Restart=always
RestartSec=5
TimeoutStopSec=70

[Install]
WantedBy=multi-user.target
```

Salin unit untuk model dua worker dengan daftar antrean masing-masing. Jaga `--timeout=60` di bawah `retry_after=90`. Untuk backend Redis gunakan `REDIS_QUEUE_RETRY_AFTER` dengan aturan yang sama. Sinyal broadcast dibatasi timeout 10 detik dan tiga percobaan dengan backoff 5 dan 15 detik. Gunakan `queue:failed` dan retry job terpilih setelah penyebab gagal diperbaiki. Pembuatan PDF besar memerlukan job terpisah dengan chunk dan timeout terukur.

Contoh unit Reverb.

```ini
[Unit]
Description=SIMPRAM Reverb
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/simopram/current
ExecStart=/usr/bin/php artisan reverb:start --host=127.0.0.1 --port=8080
Restart=always
RestartSec=5
LimitNOFILE=8192

[Install]
WantedBy=multi-user.target
```

Gunakan kebijakan retensi journald untuk keluaran process manager dan logrotate untuk log Nginx. Pada virtual host TLS `ws.simpram.example.org`, proxikan hanya endpoint WebSocket browser. Publisher internal memakai loopback.

```nginx
# Di konteks http
map $http_upgrade $connection_upgrade {
    default upgrade;
    '' close;
}

# Di virtual host TLS untuk WebSocket
location /app/ {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection $connection_upgrade;
    proxy_read_timeout 120s;
}
```

## Pemeriksaan kapasitas dan skenario uji

Ambil baseline staging pada polling kemudian ulangi dengan hybrid dengan volume dan durasi yang sama. Ukur CPU, load average dan steal menggunakan `top` atau `mpstat`; memori dan swap dengan `free -m` dan `vmstat 1`; proses PHP-FPM dan metrik MySQL; memori Redis dengan `redis-cli INFO memory` bila digunakan; backlog per queue dan `queue:failed`; koneksi Reverb dan file descriptor dari `ss` dan `/proc`; rasio 4xx/5xx serta p95 dari log Nginx; OOM dari jurnal kernel; serta ruang disk dengan `df -h`.

Uji masuk pada dua akun, notifikasi baru saat penerima offline, larangan subscription akun lain, pergantian sekolah, berhentinya polling ketika stabil, putus koneksi Reverb, dan pemulihan unread count saat reconnect. Hentikan worker lalu cek bahwa inbox database tetap bertambah. Restart worker dan pastikan tidak ada duplikasi baris. Naikkan beban bertahap sambil membandingkan backlog, latency, dan headroom. Kapasitas pengguna memerlukan hasil load test.

Regresi PHP lulus 32 tes dengan 191 asersi. Tes HTTP lokal memverifikasi tanda tangan private channel, batas akun dan sekolah, serta commit dan rollback transaksi. Tes JavaScript memverifikasi siklus fallback, reconnect, dan teardown memakai koneksi simulasi. Build Vite dan Pint lulus. Benchmark VPS dan delivery WebSocket dua browser masih memerlukan staging. Rollback operasional menggunakan mode polling serta build dan konfigurasi yang sesuai; data inbox tetap berada di database.
