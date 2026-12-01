<x-layouts::app :title="__('Detail Dokumen Terbit')">
    <div class="p-6">
        @php
            $closure = $verification->closure;
            $statusLabel = match ($status) { 'valid' => 'Terbit', 'pending' => 'Menunggu persetujuan', 'superseded' => 'Versi Lama', 'reserved' => 'Reservasi', 'cancelled' => 'Dibatalkan', 'revoked' => 'Dicabut', default => ucfirst($status) };
            $statusClasses = match ($status) { 'valid' => 'bg-green-100 text-green-700 dark:bg-green-950 dark:text-green-300', 'revoked', 'cancelled' => 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300', default => 'bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300' };
        @endphp

        <div class="mx-auto max-w-6xl space-y-6">
            @if (session('status'))
                <flux:callout color="green" :heading="session('status')" />
            @endif
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <a href="{{ route('reports.published-documents.index') }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-900 dark:hover:text-zinc-100">← Kembali ke Dokumen Terbit</a>
                    <h1 class="mt-3 text-2xl font-semibold">Detail Dokumen Terbit</h1>
                </div>
                <span class="self-start rounded-full px-2.5 py-1 text-xs font-medium {{ $statusClasses }}">{{ $statusLabel }}</span>
            </div>

            @if ($verification->isRevoked())
                <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300">
                    <div class="font-semibold">Dokumen telah dicabut</div>
                    <p class="mt-1">{{ $verification->revocation_reason ?: 'Tidak ada alasan pencabutan.' }}</p>
                </div>
            @endif

            <div class="grid gap-6 lg:grid-cols-2">
                <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-950">
                        <p class="text-xs text-zinc-500">{{ $verification->documentTypeLabel() }}</p>
                        <h2 class="mt-1 font-semibold">{{ $verification->publicTitle() }}</h2>
                        <p class="mt-2 text-sm">{{ $verification->document_number ?: 'Nomor dokumen belum tersedia' }}</p>
                    </div>
                    <dl class="mt-5 grid grid-cols-[140px_1fr] gap-x-4 gap-y-3 text-sm">
                        @if ($verification->registry_status)
                            <dt class="text-zinc-500">Sumber</dt><dd>Registrasi Eksternal</dd>
                            <dt class="text-zinc-500">Tanggal Dokumen</dt><dd>{{ data_get($verification->metadata, 'document_date') }}</dd>
                            <dt class="text-zinc-500">Penerima</dt><dd>{{ data_get($verification->metadata, 'recipient') }}</dd>
                            @if ($verification->document_batch_id)
                                <dt class="text-zinc-500">Metode</dt><dd>Penerbitan massal · Batch #{{ $verification->document_batch_id }}</dd>
                                <dt class="text-zinc-500">Kategori</dt><dd>{{ data_get($verification->metadata, 'award_category') }}</dd>
                                @if (data_get($verification->metadata, 'event_name'))
                                    <dt class="text-zinc-500">Kegiatan</dt><dd>{{ data_get($verification->metadata, 'event_name') }}</dd>
                                @endif
                            @endif
                            <dt class="text-zinc-500">Gugus Depan</dt><dd>{{ \App\Enums\ScoutAdministrationType::tryFrom(data_get($verification->metadata, 'administration_type', ''))?->label() }}</dd>
                            @if (data_get($verification->metadata, 'recipients'))
                                <dt class="text-zinc-500">Daftar penerima</dt>
                                <dd><ul class="list-inside list-disc">
                                    @foreach (data_get($verification->metadata, 'recipients', []) as $recipient)
                                        <li>{{ implode(' · ', array_filter([$recipient['name'], $recipient['scout_level'] ?? null, $recipient['class_name'] ?? null, $recipient['unit_name'] ?? null, $recipient['contact'] ?? null, $recipient['position'] ?? null])) }}</li>
                                    @endforeach
                                </ul></dd>
                            @endif
                            <dt class="text-zinc-500">Penandatangan</dt>
                            <dd>
                                @forelse (data_get($verification->metadata, 'signatories', []) as $signatory)
                                    <div>{{ $signatory['name'] }} · {{ $signatory['position'] }}{{ filled($signatory['institution'] ?? null) ? ' · '.$signatory['institution'] : '' }}</div>
                                @empty
                                    {{ data_get($verification->metadata, 'signatory') ?: '-' }} {{ data_get($verification->metadata, 'signatory_position') }}
                                @endforelse
                            </dd>
                            @if ($status === 'cancelled')
                                <dt class="text-zinc-500">Alasan Pembatalan</dt><dd>{{ $verification->revocation_reason }}</dd>
                            @endif
                        @endif
                        <dt class="text-zinc-500">Versi</dt><dd>Revisi {{ $verification->revision ?? 1 }}</dd>
                        @if ($verification->replaces_id)
                            <dt class="text-zinc-500">Menggantikan</dt><dd><a class="underline" href="{{ route('reports.published-documents.show', ['code' => $verification->replaces?->code]) }}">Lihat dokumen lama</a></dd>
                        @endif
                        @if ($verification->superseded_by_id)
                            <dt class="text-zinc-500">Digantikan oleh</dt><dd><a class="underline" href="{{ route('reports.published-documents.show', ['code' => $verification->supersededBy?->code]) }}">Lihat revisi baru</a></dd>
                        @endif
                        @if ($closure)
                            <dt class="text-zinc-500">Tahun Ajaran</dt><dd>{{ $closure->academicYear?->name ?? '-' }}</dd>
                            <dt class="text-zinc-500">Semester</dt><dd>{{ $closure->semester?->name ?? '-' }}</dd>
                            <dt class="text-zinc-500">Versi Snapshot</dt><dd>v{{ $closure->version ?? '-' }}</dd>
                        @endif
                        <dt class="text-zinc-500">Diterbitkan</dt><dd>{{ $verification->issued_at?->format('d/m/Y H:i:s') ?? '-' }}</dd>
                        <dt class="text-zinc-500">Penerbit</dt><dd>{{ $verification->issuer?->name ?? '-' }}</dd>
                        @foreach ($verification->required_signatories ?? [] as $signatory)
                            <dt class="text-zinc-500">Persetujuan</dt>
                            <dd>{{ $signatory['name'] }} — {{ in_array($signatory['user_id'], $verification->pendingSignatoryIds(), true) ? 'Menunggu persetujuan' : 'Disetujui' }}</dd>
                        @endforeach
                        @foreach ($verification->signatory_approvals ?? [] as $approval)
                            <dt class="text-zinc-500">Waktu persetujuan</dt>
                            <dd>{{ $approval['name'] }} — {{ $approval['approved_at'] }}</dd>
                        @endforeach
                    </dl>
                </section>

                @if ($qrSvg)
                <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
                    <h2 class="font-semibold">QR Verifikasi Dokumen</h2>
                    <div class="mt-4 flex flex-wrap items-start gap-4">
                        <img src="{{ $qrPng ?? $qrSvg }}" width="112" height="112" alt="QR verifikasi dokumen" class="rounded-lg bg-white p-2">
                        <div class="flex flex-1 flex-col gap-2">
                            @if ($qrPng)
                                <a href="{{ $qrPng }}" download="{{ $verification->code }}.png" class="rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700">Unduh QR PNG</a>
                            @endif
                            <a href="{{ $qrSvg }}" download="{{ $verification->code }}.svg" class="rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700">Unduh QR SVG</a>
                            <a href="{{ $publicUrl }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700">Buka Verifikasi Publik</a>
                            <div x-data="{ copied: false, showLink: false }">
                                <button type="button" x-on:click="
                                    copied = false;
                                    try {
                                        await navigator.clipboard.writeText($refs.publicLink.value);
                                        copied = true;
                                        showLink = false;
                                    } catch {
                                        showLink = true;
                                        $nextTick(() => { $refs.publicLink.focus(); $refs.publicLink.select(); });
                                    }
                                " class="rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700">Salin URL verifikasi</button>
                                <span x-show="copied" x-cloak role="status" class="text-xs text-zinc-500">Tautan disalin</span>
                                <input x-ref="publicLink" x-show="showLink" x-cloak readonly value="{{ $publicUrl }}" aria-label="URL verifikasi" class="mt-2 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700">
                            </div>
                        </div>
                    </div>
                    <details class="mt-5 space-y-4 text-sm">
                        <summary class="cursor-pointer">Kode dan integritas dokumen</summary>
                        <div><div class="text-xs text-zinc-500">Verification Code</div><code class="mt-1 block break-all rounded-lg bg-zinc-50 p-3 text-xs dark:bg-zinc-950">{{ $verification->code }}</code></div>
                        <div><div class="text-xs text-zinc-500">Snapshot SHA-256</div><code class="mt-1 block break-all rounded-lg bg-zinc-50 p-3 text-xs dark:bg-zinc-950">{{ $verification->snapshot_checksum ?? '-' }}</code></div>
                        <div><span class="text-zinc-500">Diverifikasi:</span> {{ number_format($verification->verification_count) }} kali</div>
                    </details>
                </section>
                @endif
            </div>

            <section class="rounded-xl border border-zinc-200 bg-white p-6 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                <h2 class="font-semibold">Arsip Dokumen</h2>
                @if ($verification->hasArchivedPdf())
                    <p class="mt-2 text-zinc-500">{{ $verification->file_name ?: 'PDF arsip tersedia' }}</p>
                    <p class="mt-1 break-all text-xs text-zinc-500">SHA-256 <code>{{ $verification->file_sha256 }}</code></p>
                    @if (! $verification->isRevoked())
                        @can('reports.export')
                            <a href="{{ route('reports.published-documents.download', ['code' => $verification->code]) }}" class="mt-3 inline-flex rounded-lg border border-zinc-300 px-3 py-2 font-medium dark:border-zinc-700">Unduh PDF</a>
                        @endcan
                    @endif
                @else
                    <div class="mt-3 rounded-lg border border-dashed border-zinc-300 p-6 text-center dark:border-zinc-700">
                        <p class="font-medium">Belum ada lampiran arsip</p>
                        @if ($verification->registry_status === 'issued' && ! $verification->isRevoked())
                            @can('report_verifications.manage')
                                <p class="mt-1 text-zinc-500">Lampirkan PDF setelah dokumen selesai dibuat, dicetak, atau ditandatangani.</p>
                                <form method="POST" enctype="multipart/form-data" action="{{ route('reports.published-documents.attach', ['code' => $verification->code]) }}" class="mx-auto mt-4 max-w-md space-y-3">
                                    @csrf
                                    <flux:input type="file" name="archive" accept="application/pdf,.pdf" label="PDF arsip (maks. 10 MB)" required />
                                    <flux:error name="archive" />
                                    <flux:button type="submit" variant="primary">Lampirkan Dokumen Arsip</flux:button>
                                </form>
                            @endcan
                        @endif
                    </div>
                @endif
            </section>

            @if ($registryHistory->isNotEmpty())
                <section class="rounded-xl border border-zinc-200 bg-white p-6 text-sm dark:border-zinc-800 dark:bg-zinc-900">
                    <h2 class="font-semibold">Riwayat Aktivitas</h2>
                    <ul class="mt-3 divide-y divide-zinc-200 dark:divide-zinc-800">
                        @foreach ($registryHistory as $event)
                            <li class="flex flex-wrap justify-between gap-x-4 py-2">
                                <span>{{ match ($event->action) {
                                    'document.external.draft' => 'Draft disimpan',
                                    'document.external.reserved' => 'Nomor direservasi',
                                    'document.external.issued' => 'Dokumen diterbitkan',
                                    'document.external.cancelled' => 'Registrasi dibatalkan',
                                    'report.pdf.issued' => 'Arsip PDF dilampirkan',
                                    default => $event->description ?: $event->action,
                                } }}</span>
                                <span class="text-zinc-500">{{ $event->user?->name ?? '-' }} · {{ $event->created_at?->format('d/m/Y H:i') }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
</x-layouts::app>
