<x-verification-page :title="isset($shareUrl) ? 'Bagikan Bukti Verifikasi' : 'Verifikasi Penerima'" label="Akses privat">
    @if (isset($shareUrl))
        <section class="inset">
            <h2>Tautan siap dibagikan</h2>
            <p class="muted">Berlaku sampai {{ $expiresAt->copy()->setTimezone('Asia/Makassar')->format('d/m/Y H:i') }} WITA. Siapa pun yang memiliki tautan dapat melihat hasil verifikasi {{ $disclosure === 'status_only' ? 'tanpa nama penerima' : 'beserta nama penerima' }}.</p>
        </section>
        <div class="actions">
            <label for="share-url">Tautan verifikasi privat</label>
            <input id="share-url" class="field" type="text" readonly value="{{ $shareUrl }}" spellcheck="false">
            <button id="copy-link" type="button" class="primary" hidden>Salin Tautan</button>
            <p id="copy-status" class="muted" role="status"></p>
            <a class="secondary" href="{{ route('reports.published-documents.show', $code) }}">Kembali ke Detail Dokumen</a>
        </div>
        <script>
            const copy = document.getElementById('copy-link');
            const link = document.getElementById('share-url');
            copy.hidden = false;
            copy.addEventListener('click', async () => {
                link.select();
                try {
                    await navigator.clipboard.writeText(link.value);
                    document.getElementById('copy-status').textContent = 'Tautan disalin.';
                } catch {
                    document.getElementById('copy-status').textContent = 'Tautan dipilih. Salin dengan perangkat Anda.';
                }
            });
        </script>
    @elseif ($verified ?? false)
        @php
            $result = match ($validity) {
                'valid' => 'Berlaku bagi penerima ini',
                'removed' => 'Tidak lagi berlaku bagi penerima ini',
                'revoked' => 'Dokumen dicabut',
                'not_listed_in_version' => 'Penerima tidak tercantum pada versi ini',
                default => 'Tidak berlaku untuk versi ini',
            };
        @endphp
        <section class="status-panel" data-tone="{{ $validity === 'valid' ? 'success' : 'danger' }}">
            <span class="status-mark" aria-hidden="true">
                @if ($validity === 'valid')
                    <flux:icon.shield-check class="icon" />
                @else
                    <flux:icon.x-circle class="icon" />
                @endif
            </span>
            <h2>{{ $result }}</h2>
        </section>
        <dl class="data-grid" aria-label="Hasil verifikasi penerima">
            @isset($recipient)
                <div class="data-row"><dt>Penerima</dt><dd>{{ $recipient }}</dd></div>
            @endisset
            <div class="data-row"><dt>Nomor dokumen</dt><dd>{{ $number }}</dd></div>
            <div class="data-row"><dt>Jenis dokumen</dt><dd>{{ $documentType }}</dd></div>
            <div class="data-row"><dt>Versi diverifikasi</dt><dd>Versi {{ $version }}</dd></div>
            <div class="data-row"><dt>Versi terbaru</dt><dd>Versi {{ $latestVersion }}</dd></div>
            <div class="data-row"><dt>Tercantum pada versi terbaru</dt><dd>{{ $listedInLatest ? 'Ya' : 'Tidak' }}</dd></div>
        </dl>
    @else
        @if ($failed ?? false)
            <section class="status-panel" data-tone="danger" role="alert">
                <h2>Akses verifikasi tidak tersedia.</h2>
                <p class="muted">Periksa kode yang Anda terima atau minta tautan baru kepada penerbit.</p>
            </section>
        @endif
        <form method="POST" action="{{ ($manual ?? false) ? route('reports.verify-recipient.manual-submit') : route('reports.verify-recipient.verify', $code) }}" class="verification-form">
            @csrf
            @if ($manual ?? false)
                <label for="document-hash">Hash dokumen SHA-256</label>
                <input id="document-hash" class="field" name="document_hash" required minlength="64" maxlength="64" spellcheck="false" autocapitalize="none">
            @endif
            <label for="credential">Kode Verifikasi Penerima (RVC)</label>
            <input id="credential" class="field" name="credential" type="password" required maxlength="80" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="credential-help">
            <p id="credential-help" class="muted">Masukkan kode yang tercetak pada dokumen, atau gunakan tautan privat dari penerbit.</p>
            <button type="submit" class="primary"><flux:icon.shield-check class="icon" aria-hidden="true" /> Verifikasi Penerima</button>
        </form>
        <script>
            const fragment = window.location.hash.slice(1);
            if (/^[a-f0-9]{64}$/.test(fragment)) {
                document.getElementById('credential').value = fragment;
                window.history.replaceState(null, '', window.location.pathname);
            }
        </script>
    @endif

    <section class="privacy">
        <flux:icon.lock-closed class="icon" aria-hidden="true" />
        <div>
            <h2>Akses terbatas pada satu penerima</h2>
            <p class="muted">Hasil memuat nomor dokumen, versi, dan keberlakuan penerima. Nama tampil sesuai izin tautan atau kode yang digunakan.</p>
        </div>
    </section>
    @if (! isset($shareUrl) && $code !== '')
        <a class="secondary" href="{{ route('reports.verify', $code) }}">Lihat Verifikasi Dokumen</a>
    @endif
</x-verification-page>
