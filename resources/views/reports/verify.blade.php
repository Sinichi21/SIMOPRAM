@php
    $closure = $verification->closure;
    $scannedVersion = $verification->revision ?? 1;
    $historical = $latestRevision !== null && $scannedVersion < $latestRevision;
    $individualAvailable = $verification->registry_status === 'issued';
    [$heading, $description, $tone] = match ($status) {
        'valid' => $historical
            ? ['Berlaku — Versi Historis', 'Dokumen telah direvisi. Versi yang dipindai tetap berlaku.', 'success']
            : [$individualAvailable ? 'Dokumen Telah Terbit' : 'Dokumen Valid', $individualAvailable ? 'Versi yang dipindai adalah versi terbaru dan masih berlaku.' : 'Kode verifikasi terdaftar dan dokumen masih berstatus resmi.', 'success'],
        'limited' => ['Berlaku Terbatas', 'Daftar penerima telah berubah. Verifikasi individu untuk memeriksa keberlakuan bagi penerima tertentu.', 'warning'],
        'invalid' => ['Tidak Berlaku', 'Hubungi penerbit untuk memperoleh versi terbaru.', 'danger'],
        'revoked' => ['Dokumen Dicabut', 'Penerbit telah mencabut dokumen ini.', 'danger'],
        'superseded' => ['Dokumen Versi Lama', 'Dokumen pernah diterbitkan resmi. Data sumbernya telah diperbarui.', 'warning'],
        'reserved' => ['Nomor Direservasi — Belum Terbit', 'Nomor dokumen telah dialokasikan, tetapi dokumen belum resmi diterbitkan.', 'warning'],
        'pending' => ['Menunggu Persetujuan Penandatangan', 'Dokumen belum memperoleh seluruh persetujuan yang diperlukan.', 'warning'],
        'cancelled' => ['Registrasi Dibatalkan', 'Nomor yang pernah dialokasikan tetap tercatat.', 'danger'],
        default => ['Status Belum Tersedia', 'Hubungi penerbit untuk informasi dokumen ini.', 'warning'],
    };
    $rows = [
        'Nomor dokumen' => $verification->document_number ?: '—',
        'Jenis dokumen' => $verification->documentTypeLabel(),
        'Judul' => $verification->publicTitle(),
        'Kegiatan' => data_get($verification->metadata, 'security_classification', 'Biasa') === 'Biasa'
            ? data_get($verification->metadata, 'event_name') : null,
        'Penerbit' => $verification->school?->name ?? '—',
        'Versi dipindai' => 'Versi '.$scannedVersion,
        'Versi terbaru' => $latestRevision !== null ? 'Versi '.$latestRevision : null,
        'Tanggal dokumen' => $verification->registry_status ? data_get($verification->metadata, 'document_date') : null,
        'Diterbitkan' => $verification->issued_at?->format('d/m/Y H:i:s'),
        'Tahun ajaran' => $closure?->academicYear?->name ?? data_get($verification->metadata, 'academic_year'),
        'Semester' => $closure?->semester?->name ?? data_get($verification->metadata, 'semester'),
        'Versi snapshot' => $closure ? 'v'.$closure->version : null,
        'Periode' => $closure ? null : data_get($verification->metadata, 'period'),
        'Kelas' => $closure ? null : data_get($verification->metadata, 'classroom'),
    ];
@endphp

<x-verification-page title="Verifikasi Dokumen">
    <section class="status-panel" data-tone="{{ $tone }}" aria-labelledby="document-status">
        <span class="status-mark" aria-hidden="true">
            @if ($tone === 'success')
                <flux:icon.shield-check class="icon" />
            @elseif ($tone === 'danger')
                <flux:icon.x-circle class="icon" />
            @else
                <flux:icon.exclamation-triangle class="icon" />
            @endif
        </span>
        <h2 id="document-status">{{ $heading }}</h2>
        <p class="muted">{{ $description }}</p>
    </section>

    <dl class="data-grid" aria-label="Informasi dokumen">
        @foreach ($rows as $label => $value)
            @if (filled($value))
                <div class="data-row"><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endif
        @endforeach
    </dl>

    @if ($publicChanges->isNotEmpty())
        <section class="inset">
            <h2>Ringkasan perubahan</h2>
            <ul class="change-list">
                @foreach ($publicChanges as $change)
                    <li><strong>Versi {{ $change->revision }}</strong> · {{ $change->revision_summary }}</li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="privacy">
        <flux:icon.lock-closed class="icon" aria-hidden="true" />
        <div>
            <h2>Privasi penerima dilindungi</h2>
            <p class="muted">Daftar penerima dan isi dokumen tidak ditampilkan kepada publik.</p>
        </div>
    </section>

    @if ($individualAvailable)
        <a class="primary" href="{{ route('reports.verify-recipient.show', $verification->code) }}">
            <flux:icon.shield-check class="icon" aria-hidden="true" />
            Verifikasi Individu
        </a>
        <a class="secondary" href="{{ route('reports.verify-recipient.manual') }}">Verifikasi dengan Hash Dokumen</a>
    @endif

    <details>
        <summary>Informasi teknis</summary>
        <dl class="technical">
            <div><dt>Kode verifikasi</dt><dd><code>{{ $verification->code }}</code></dd></div>
            <div><dt>Checksum data sumber SHA-256</dt><dd><code>{{ $verification->snapshot_checksum ?? '—' }}</code></dd></div>
        </dl>
    </details>
</x-verification-page>
