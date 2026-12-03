<x-layouts::app :title="__('Detail Dokumen Terbit')">
    <div class="p-6">
        @php
            $closure = $verification->closure;
            $statusLabel = match ($verification->revision_state ?? $status) { 'published' => match ($status) { 'limited' => 'Berlaku terbatas', 'invalid' => 'Tidak berlaku', 'revoked' => 'Dicabut', default => 'Terbit' }, 'valid' => 'Terbit', 'pending', 'pending_approval' => 'Menunggu persetujuan', 'rejected' => 'Ditolak', 'limited' => 'Berlaku terbatas', 'invalid' => 'Tidak berlaku', 'superseded' => 'Versi Lama', 'reserved' => 'Reservasi', 'cancelled' => 'Dibatalkan', 'revoked' => 'Dicabut', default => ucfirst($status) };
            $statusClasses = match ($status) { 'valid' => 'bg-green-100 text-green-700 dark:bg-green-950 dark:text-green-300', 'revoked', 'cancelled' => 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300', default => 'bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300' };
            $snapshotRecipients = $verification->metadata['recipients'] ?? [];
            $latestPublished = $versions->firstWhere('registry_status', 'issued');
            $latestRecipients = $latestPublished?->metadata['recipients'] ?? $snapshotRecipients;
            $recipientKey = fn (array $recipient) => isset($recipient['identity_type'], $recipient['identity_id'])
                ? $recipient['identity_type'].':'.$recipient['identity_id'] : null;
            $activeIdentities = collect($latestRecipients)->map($recipientKey)->filter()->unique();
            $historicalCount = $versions->where('registry_status', 'issued')
                ->flatMap(fn ($version) => $version->metadata['recipients'] ?? [])->map($recipientKey)
                ->filter()->unique()->diff($activeIdentities)->count();
            $batchId = $verification->document_batch_id ?? $verification->revisionRoot?->document_batch_id;
            $recipientMode = match ($verification->metadata['recipient_mode'] ?? null) { 'individual' => 'Individual', 'collective' => 'Kolektif', default => null };
            $mayManage = $verification->registry_status === 'issued' && ! $verification->isRevoked() && auth()->user()->can('report_verifications.manage');
            $mayRevise = $mayManage && $verification->document_type === 'external' && $latestPublished?->id === $verification->id;
            $mayLinkAchievement = auth()->user()->can('gudep.manage') || auth()->user()->can('gudep.development.manage');
        @endphp

        <div class="mx-auto max-w-5xl space-y-4" x-data="{ tab: '{{ request('tab') === 'recipients' ? 'recipients' : ($verification->revision_state === 'pending_approval' ? 'versions' : 'information') }}' }">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <a href="{{ route('reports.published-documents.index') }}" wire:navigate class="text-sm text-zinc-500 hover:text-zinc-900 dark:hover:text-zinc-100">← Kembali ke Dokumen Terbit</a>
                    <h1 class="mt-3 text-2xl font-semibold">Detail Dokumen Terbit</h1>
                </div>
                <span class="self-start rounded-full px-2.5 py-1 text-xs font-medium {{ $statusClasses }}">{{ $statusLabel }}</span>
            </div>

            <section class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-800 dark:bg-zinc-950">
                <p class="text-xs font-medium uppercase tracking-wide text-zinc-600 dark:text-zinc-400">{{ $verification->documentTypeLabel() }} @if ($recipientMode) · {{ $recipientMode }} @endif</p>
                <h2 class="mt-1 text-lg font-semibold">{{ $verification->publicTitle() }}</h2>
                <p class="mt-3 font-medium">{{ $verification->document_number ?: 'Nomor dokumen belum tersedia' }}</p>
                <p class="text-sm text-zinc-600 dark:text-zinc-400">Versi {{ $verification->revision ?? 1 }} · {{ $batchId ? 'Penerbitan Massal' : ($verification->registry_status ? 'Registrasi Eksternal' : 'Penerbitan Internal') }}</p>
            </section>
            <div class="flex flex-wrap gap-2">
                @if ($mayRevise)
                    <flux:button :href="route('reports.published-documents.revisions.edit', $verification->code)" wire:navigate variant="primary" icon="pencil-square">Revisi Dokumen</flux:button>
                @endif
                @if ($qrSvg)
                    <flux:button icon="qr-code" x-on:click="tab = 'verification'">QR Dokumen</flux:button>
                @endif
                <flux:button icon="paper-clip" x-on:click="tab = 'archive'">Arsip</flux:button>
                @if ($mayManage)
                    <flux:dropdown>
                        <flux:button icon="ellipsis-horizontal" aria-label="Tindakan lainnya">Tindakan lainnya</flux:button>
                        <flux:menu>
                            @if (collect($snapshotRecipients)->contains(fn (array $recipient) => $recipientKey($recipient) !== null))
                                <flux:modal.trigger name="document-share"><flux:menu.item>Bagikan Bukti Verifikasi</flux:menu.item></flux:modal.trigger>
                            @endif
                            @if ($batchId && $recipientMode === 'Individual')
                                <flux:menu.item wire:navigate :href="route('reports.published-documents.entity.choose', ['code' => $verification->code, 'entity' => 'penerima-batch'])">Terbitkan Dokumen Tambahan</flux:menu.item>
                            @endif
                            @if ($mayLinkAchievement && $activeIdentities->isNotEmpty())
                                <flux:menu.item wire:navigate :href="route('reports.published-documents.entity.choose', ['code' => $verification->code, 'entity' => 'prestasi'])">Hubungkan Prestasi Anggota</flux:menu.item>
                            @endif
                            @if ($verification->distributed_at === null && in_array($status, ['valid', 'limited'], true))
                                <flux:modal.trigger name="document-distribution"><flux:menu.item>Tandai Sudah Diedarkan</flux:menu.item></flux:modal.trigger>
                            @endif
                            <flux:menu.separator />
                            <flux:modal.trigger name="document-revoke"><flux:menu.item variant="danger">Cabut Dokumen</flux:menu.item></flux:modal.trigger>
                        </flux:menu>
                    </flux:dropdown>
                @endif
            </div>
            @if ($mayManage)
                @if ($verification->distributed_at === null && in_array($status, ['valid', 'limited'], true))
                    <flux:modal name="document-distribution" class="w-full max-w-md">
                        <form method="POST" action="{{ route('reports.published-documents.distribute', $verification->code) }}" class="space-y-3">
                            @csrf
                            <flux:heading size="lg">Catat Distribusi</flux:heading>
                            <p class="text-sm">Konfirmasikan bahwa versi {{ $verification->revision ?? 1 }} dokumen {{ $verification->document_number }} sudah diedarkan.</p>
                            <flux:button type="submit" variant="primary">Konfirmasi Distribusi</flux:button>
                        </form>
                    </flux:modal>
                @endif
                <flux:modal name="document-revoke" class="w-full max-w-lg">
                    <form method="POST" action="{{ route('reports.published-documents.revoke', $verification->code) }}" class="space-y-4">
                        @csrf
                        <flux:heading size="lg">Cabut Dokumen</flux:heading>
                        <p class="text-sm">Pencabutan berlaku untuk seluruh versi {{ $verification->document_number }}. QR historis tetap dapat dipindai dengan status Dicabut.</p>
                        <flux:textarea name="reason" label="Alasan pencabutan" required maxlength="2000" />
                        <flux:button type="submit" variant="danger">Konfirmasi Pencabutan</flux:button>
                    </form>
                </flux:modal>
            @endif
            <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                @foreach (['Versi terbaru' => $latestPublished?->revision ?? ($verification->revision ?? 1), 'Penerima aktif' => $latestPublished && ! $verification->isRevoked() ? count($latestRecipients) : '—', 'Penerima historis' => $historicalCount, 'Arsip versi ini' => $verification->hasArchivedPdf() ? 'Tersedia' : 'Belum ada'] as $label => $value)
                    <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800"><dt class="text-xs text-zinc-600 dark:text-zinc-400">{{ $label }}</dt><dd class="mt-1 text-sm font-semibold">{{ $value }}</dd></div>
                @endforeach
            </dl>
            <nav class="flex flex-wrap gap-1 border-b border-zinc-200 pb-2 dark:border-zinc-800" aria-label="Bagian detail dokumen">
                @foreach (['information' => 'Informasi', 'recipients' => 'Penerima', 'versions' => 'Versi', 'verification' => 'QR dan Verifikasi', 'archive' => 'Arsip', 'audit' => 'Audit Trail'] as $section => $label)
                    @continue(($section === 'versions' && $versions->isEmpty()) || ($section === 'verification' && ! $qrSvg) || ($section === 'audit' && $registryHistory->isEmpty()))
                    <button type="button" class="rounded-lg px-3 py-2 text-sm font-medium" :class="tab === '{{ $section }}' ? 'bg-zinc-100 text-zinc-950 dark:bg-zinc-800 dark:text-white' : 'text-zinc-600 dark:text-zinc-400'" :aria-pressed="tab === '{{ $section }}'" x-on:click="tab = '{{ $section }}'">{{ $label }}</button>
                @endforeach
            </nav>

            <section x-show="tab === 'recipients'" x-cloak x-data="{ codeIdentity: '', codeName: '' }" class="space-y-3">
                <form method="GET" class="flex items-end gap-2">
                    <input type="hidden" name="tab" value="recipients">
                    <flux:input type="search" name="recipientSearch" :value="$recipientSearch" label="Cari penerima pada versi ini" maxlength="255" />
                    <flux:button type="submit">Cari</flux:button>
                </form>
                @if ($mayPrint && ! $verification->isRevoked())
                    <div class="flex flex-wrap gap-2">
                        <flux:button :href="route('reports.published-documents.print-data', ['code' => $verification->code, 'download' => 1])" icon="arrow-down-tray">Data Pencetakan CSV</flux:button>
                        <flux:button :href="route('reports.published-documents.print-data', ['code' => $verification->code, 'download' => 1, 'format' => 'xlsx'])" icon="arrow-down-tray">Data Pencetakan XLSX</flux:button>
                        @if (count($printCodes) < collect($recipientPage->items())->whereNotNull('identity_id')->count())
                            <form method="POST" action="{{ route('reports.published-documents.print-codes.prepare', $verification->code) }}">
                                @csrf
                                <flux:button type="submit">Siapkan Kode Penerima</flux:button>
                            </form>
                        @endif
                    </div>
                @endif
                <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-800">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th scope="col" class="p-3">Nama</th><th scope="col" class="p-3">Golongan / kelas</th>@if ($mayPrint)<th scope="col" class="p-3">Kode Verifikasi Penerima</th>@endif<th scope="col" class="p-3">Status</th></tr></thead>
                        <tbody>
                            @forelse ($recipientPage as $recipient)
                                @php
                                    $identity = isset($recipient['identity_type'], $recipient['identity_id']) ? $recipient['identity_type'].':'.$recipient['identity_id'] : null;
                                    $validity = $identity && $verification->registry_status === 'issued' ? $verification->recipientValidity($identity) : null;
                                @endphp
                                <tr class="border-t border-zinc-200 dark:border-zinc-800">
                                    <td class="p-3 font-medium">{{ $recipient['name'] }}</td>
                                    <td class="p-3">{{ implode(' · ', array_filter([$recipient['scout_level'] ?? null, $recipient['class_name'] ?? null, $recipient['unit_name'] ?? null])) ?: '—' }}</td>
                                    @if ($mayPrint)
                                        <td class="p-3">
                                            @isset($printCodes[$identity])
                                                <code>{{ $printCodes[$identity] }}</code>
                                                <flux:button size="xs" variant="ghost" icon="clipboard-document" x-data="{ copied: false }" x-on:click="navigator.clipboard.writeText(@js($printCodes[$identity])).then(() => copied = true)" x-bind:aria-label="copied ? 'Kode disalin' : 'Salin kode penerima'" />
                                            @else
                                                —
                                            @endisset
                                            @if ($identity && ! $verification->isRevoked())
                                                <flux:modal.trigger name="manage-recipient-code">
                                                    <flux:button size="xs" variant="ghost" x-on:click="codeIdentity = @js($identity); codeName = @js($recipient['name'])">Kelola</flux:button>
                                                </flux:modal.trigger>
                                            @endif
                                        </td>
                                    @endif
                                    <td class="p-3">{{ match ($validity) { 'valid' => 'Berlaku', 'removed' => 'Dikeluarkan', 'invalid' => 'Tidak berlaku', 'revoked' => 'Dicabut', default => '—' } }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ $mayPrint ? 4 : 3 }}" class="p-4 text-zinc-500">{{ $recipientSearch === '' ? 'Belum ada snapshot penerima.' : 'Penerima tidak ditemukan.' }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $recipientPage->links() }}
                @if ($mayPrint && ! $verification->isRevoked())
                    <flux:modal name="manage-recipient-code" class="w-full max-w-md">
                        <form method="POST" action="{{ route('reports.published-documents.print-codes.change', $verification->code) }}" class="space-y-3">
                            @csrf
                            <input type="hidden" name="identity" x-bind:value="codeIdentity">
                            <flux:heading size="lg">Kelola Kode Penerima</flux:heading>
                            <p class="text-sm font-medium" x-text="codeName"></p>
                            <p class="text-sm">Kode yang sudah dicetak tidak dapat digunakan setelah diperbarui atau dicabut.</p>
                            <div class="flex flex-wrap gap-2">
                                <flux:button type="submit" name="operation" value="rotate" variant="primary">Perbarui Kode</flux:button>
                                <flux:button type="submit" name="operation" value="revoke" variant="danger">Cabut Kode</flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endif
            </section>

            @if ($errors->any())
                <flux:callout color="red" :heading="$errors->first()" />
            @endif
            @if ($versions->isNotEmpty())
                <flux:card x-show="tab === 'versions'" x-cloak class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:heading size="lg">Riwayat versi</flux:heading>
                        <flux:badge color="zinc">Versi {{ $verification->revision ?? 1 }}</flux:badge>
                    </div>
                    @if ($verification->revision_state !== null)
                        <p class="text-sm">Ringkasan publik · {{ $verification->revision_summary }}</p>
                        @can('report_verifications.manage')
                            <p class="text-sm">Alasan internal · {{ $verification->revision_reason }}</p>
                        @endcan
                    @endif
                    <div class="flex flex-wrap gap-2">
                        @foreach ($versions as $version)
                            <flux:button size="sm" :variant="$version->id === $verification->id ? 'filled' : 'ghost'" :aria-current="$version->id === $verification->id ? 'page' : null" :href="route('reports.published-documents.show', $version->code)">
                                Versi {{ $version->revision ?? 1 }} · {{ match ($version->revision_state ?? 'published') { 'pending_approval' => 'Menunggu persetujuan', 'rejected' => 'Ditolak', default => 'Terbit' } }}
                            </flux:button>
                        @endforeach
                    </div>
                    @if ($verification->revision_state === 'pending_approval' && auth()->user()->isSuperAdmin() && auth()->id() !== (int) $verification->revision_requested_by)
                        <form method="POST" action="{{ route('reports.published-documents.revisions.decide', $verification->code) }}" class="flex gap-2">
                            @csrf
                            <flux:button type="submit" name="decision" value="approve" variant="primary">Setujui dan terbitkan</flux:button>
                            <flux:button type="submit" name="decision" value="reject">Tolak</flux:button>
                        </form>
                    @endif
                </flux:card>
            @endif
            @if (session('status'))
                <flux:callout color="green" :heading="session('status')" />
            @endif
            @if ($verification->registry_status === 'issued' && ! $verification->isRevoked())
                @can('report_verifications.manage')
                    <flux:modal name="document-share" class="w-full max-w-lg space-y-3">
                        <flux:heading size="lg">Bagikan Bukti Verifikasi</flux:heading>
                        <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ $verification->document_number }} · Versi {{ $verification->revision ?? 1 }}</p>
                        <form method="POST" action="{{ route('reports.published-documents.recipient-links.issue', $verification->code) }}" class="space-y-3">
                            @csrf
                            <flux:select name="identity" label="Penerima terdaftar" required>
                                @foreach ($verification->metadata['recipients'] ?? [] as $recipient)
                                    @isset($recipient['identity_type'], $recipient['identity_id'])
                                        <flux:select.option value="{{ $recipient['identity_type'] }}:{{ $recipient['identity_id'] }}">{{ $recipient['name'] }}</flux:select.option>
                                    @endisset
                                @endforeach
                            </flux:select>
                            <flux:select name="purpose" label="Tujuan penggunaan">
                                <flux:select.option value="">Pilih bila diperlukan</flux:select.option>
                                <flux:select.option value="registration">Pendaftaran</flux:select.option>
                                <flux:select.option value="employment">Keperluan pekerjaan</flux:select.option>
                                <flux:select.option value="administration">Administrasi</flux:select.option>
                                <flux:select.option value="other">Lainnya</flux:select.option>
                            </flux:select>
                            <flux:select name="duration" label="Masa berlaku">
                                <flux:select.option value="1">24 jam</flux:select.option>
                                <flux:select.option value="3">3 hari</flux:select.option>
                                <flux:select.option value="7">7 hari</flux:select.option>
                                <flux:select.option value="30">30 hari</flux:select.option>
                            </flux:select>
                            <flux:select name="disclosure" label="Informasi yang dibagikan">
                                <flux:select.option value="named">Nama, informasi dokumen, dan status</flux:select.option>
                                <flux:select.option value="status_only">Informasi dokumen dan status tanpa nama</flux:select.option>
                            </flux:select>
                            <div class="flex flex-wrap gap-2">
                                <flux:button type="submit" variant="primary">Buat tautan</flux:button>
                                <flux:button type="submit" :formaction="route('reports.published-documents.recipient-links.revoke', $verification->code)" name="_method" value="DELETE" variant="danger">Cabut tautan penerima</flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endcan
            @endif
            @if ($verification->isRevoked())
                <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300">
                    <div class="font-semibold">Dokumen telah dicabut</div>
                    <p class="mt-1">{{ $verification->revocation_reason ?: 'Tidak ada alasan pencabutan.' }}</p>
                </div>
            @endif

            <div>
                <section x-show="tab === 'information'" class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                    <dl class="mt-5 grid grid-cols-[140px_1fr] gap-x-4 gap-y-3 text-sm">
                        @if ($verification->registry_status)
                            <dt class="text-zinc-500">Sumber</dt><dd>Registrasi Eksternal</dd>
                            <dt class="text-zinc-500">Tanggal Dokumen</dt><dd>{{ data_get($verification->metadata, 'document_date') }}</dd>
                            <dt class="text-zinc-500">Penerima</dt><dd>{{ data_get($verification->metadata, 'recipient') }}</dd>
                            <dt class="text-zinc-500">Jenis dokumen</dt><dd>{{ $verification->documentTypeLabel() }}</dd>
                            @if (data_get($verification->metadata, 'event_name'))
                                <dt class="text-zinc-500">Kegiatan</dt><dd>{{ data_get($verification->metadata, 'event_name') }}</dd>
                            @endif
                            @if ($verification->document_batch_id)
                                <dt class="text-zinc-500">Metode</dt><dd>Penerbitan massal · Batch #{{ $verification->document_batch_id }}</dd>
                            @endif
                            @if (filled(data_get($verification->metadata, 'award_category')) && data_get($verification->metadata, 'award_category') !== $verification->documentTypeLabel())
                                <dt class="text-zinc-500">Kategori penghargaan arsip</dt><dd>{{ data_get($verification->metadata, 'award_category') }}</dd>
                            @endif
                            <dt class="text-zinc-500">Gugus Depan</dt><dd>{{ \App\Enums\ScoutAdministrationType::tryFrom(data_get($verification->metadata, 'administration_type', ''))?->label() }}</dd>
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
                        @if ($verification->registry_status === 'issued')
                            <dt class="text-zinc-500">Distribusi versi ini</dt><dd>{{ $verification->distributed_at ? 'Sudah diedarkan · '.$verification->distributed_at->format('d/m/Y H:i') : 'Belum tercatat' }}</dd>
                        @endif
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
                <section x-show="tab === 'verification'" x-cloak class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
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

            <section x-show="tab === 'archive'" x-cloak class="rounded-xl border border-zinc-200 bg-white p-6 text-sm dark:border-zinc-800 dark:bg-zinc-900">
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
                                <flux:modal.trigger name="document-archive"><flux:button class="mt-3" icon="paper-clip">Lampirkan Arsip</flux:button></flux:modal.trigger>
                                <flux:modal name="document-archive" class="w-full max-w-xl space-y-4">
<form method="POST" enctype="multipart/form-data" action="{{ route('reports.published-documents.attach', ['code' => $verification->code]) }}" class="mx-auto mt-4 max-w-md space-y-3">
                                    @csrf
                                    <flux:input type="file" name="archive" accept="application/pdf,.pdf" label="PDF arsip (maks. 10 MB)" required />
                                    <flux:error name="archive" />
                                    <flux:button type="submit" variant="primary">Lampirkan Dokumen Arsip</flux:button>
                                </form>
                            </flux:modal>
                            @endcan
                        @endif
                    </div>
                @endif
            </section>

            @if ($registryHistory->isNotEmpty())
                <section x-show="tab === 'audit'" x-cloak class="rounded-xl border border-zinc-200 bg-white p-6 text-sm dark:border-zinc-800 dark:bg-zinc-900">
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
                                    'document.version.distributed' => 'Distribusi versi dicatat',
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
