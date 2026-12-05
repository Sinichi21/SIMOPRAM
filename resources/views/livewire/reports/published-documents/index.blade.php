<div class="space-y-6">
    <flux:error name="document" />
    @if (session('status'))
        <div class="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-800 dark:border-green-900 dark:bg-green-950/30 dark:text-green-300">
            {{ session('status') }}
        </div>
    @endif

    <div>
        <h1 class="text-2xl font-semibold">Dokumen Terbit</h1>
        <p class="mt-1 text-sm text-zinc-500">Administrasi Persuratan SIMPRAM</p>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
        @foreach ([
            ['Total Dokumen', $statistics['total']],
            ['Dokumen Terbit', $statistics['valid']],
            ['Reservasi Nomor', $statistics['reserved']],
            ['Versi Lama', $statistics['superseded']],
            ['Dokumen Dicabut', $statistics['revoked']],
            ['Total Verifikasi', $statistics['verification_count']],
        ] as [$label, $value])
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <div class="text-xs text-zinc-500">{{ $label }}</div>
                <div class="mt-1 text-xl font-semibold">{{ number_format($value) }}</div>
            </div>
        @endforeach
    </div>

    @can('report_verifications.manage')
        <div class="flex flex-wrap gap-2">
            <flux:button variant="primary" icon="plus" wire:click="openRegistry">Registrasi dokumen</flux:button>
            <flux:button wire:click="openBulkRegistry">Terbitkan massal</flux:button>
            <flux:button wire:click="$toggle('showBatches')">{{ $showBatches ? 'Tutup daftar batch' : 'Daftar batch' }}</flux:button>
        </div>
        <flux:modal wire:model.self="showRegistryForm" class="w-full md:max-w-2xl">
            @if ($bulkStep >= 2)
                @include('livewire.reports.published-documents.bulk-recipients')
            @else
            <form wire:submit="{{ $bulkStep === 1 ? 'nextBulkStep' : "registerExternal('issued')" }}" class="space-y-4">
                <flux:heading size="lg">{{ $bulkStep === 1 ? 'Penerbitan Massal · Informasi Dokumen' : 'Registrasi Dokumen Eksternal' }}</flux:heading>
                @if ($assessmentSource !== [])
                    <p class="text-sm">{{ $assessmentSource['activity']['name'] }} · {{ $assessmentSource['award'] }} · {{ $assessmentSource['winner'] }}</p>
                @endif
                <div class="grid gap-4 sm:grid-cols-2">
                <flux:input label="Judul atau perihal" wire:model="registry.title" />
                <flux:input label="Tanggal dokumen" wire:model="registry.document_date" type="date" />
                @if ($bulkStep === 0)
                    <flux:input label="Ringkasan penerima atau tujuan surat (opsional jika sudah memilih penerima)" wire:model="registry.recipient" />
                @endif
                    <div class="space-y-1" x-data x-on:select-search-create="$wire.addDocumentType($event.detail)">
                        <flux:select label="Jenis dokumen" wire:model="registry.type_id" placeholder="Cari atau pilih jenis dokumen" :data-select-search-create="auth()->user()->can('document_types.create') ? 'true' : null">
                            @foreach ($letterTypes as $type)
                                <flux:select.option value="{{ $type->id }}" data-select-search-name="{{ $type->name }}">{{ $type->code }} · {{ $type->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="newDocumentType" />
                        @can('document_types.view')
                            <a class="text-xs font-medium text-emerald-800 hover:underline dark:text-emerald-300" href="{{ route('letters.document-types') }}">Master jenis dokumen</a>
                        @endcan
                    </div>
                    <flux:select label="Semester kegiatan" wire:model.live="registrySemester">
                        <flux:select.option value="active">Semester aktif</flux:select.option>
                        @foreach ($registrySemesters as $semester)
                            <flux:select.option value="{{ $semester->id }}">{{ $semester->name }} · {{ $semester->academicYear?->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:key="registry-activity-{{ $registrySemester }}" label="Kegiatan (opsional)" wire:model="registry.activity_id" :description="$registryActivities->isEmpty() ? 'Belum ada kegiatan pada semester ini.' : null">
                        <flux:select.option value="">Tanpa kegiatan</flux:select.option>
                        @foreach ($registryActivities as $activityId => $activityTitle)
                            <flux:select.option value="{{ $activityId }}">{{ $activityTitle }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select label="Bidang penomoran" wire:model="registry.field_id" placeholder="Pilih bidang">
                        @foreach ($letterFields as $field)
                            <flux:select.option value="{{ $field->id }}">{{ $field->code }} · {{ $field->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select label="Penerbit" wire:model.live="registry.administration_type">
                        @foreach (\App\Enums\ScoutAdministrationType::options() as $value => $label)
                            <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select label="Klasifikasi keamanan" wire:model="registry.security_classification">
                        @foreach (['Biasa', 'Terbatas', 'Rahasia'] as $classification)
                            <flux:select.option value="{{ $classification }}">{{ $classification }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @if ($bulkStep === 1)
                        <flux:select label="Mode penerbitan" wire:model.live="bulkMode">
                            <flux:select.option value="individual">Perorangan</flux:select.option>
                            <flux:select.option value="collective">Kolektif</flux:select.option>
                        </flux:select>
                        @if ($bulkMode === 'collective')
                            <flux:input label="Nama kelompok" wire:model="bulkGroupName" />
                        @endif
                    @endif
                </div>
                @if ($bulkStep === 0)
                    @include('livewire.reports.published-documents.recipient-selector')
                    <flux:error name="registry.recipient" />
                @endif
                @include('livewire.reports.published-documents.signatory-selector')
                <flux:textarea label="Catatan internal (opsional)" wire:model="registry.notes" rows="2" />
                <flux:error name="registry" />
                <div class="flex flex-wrap justify-end gap-2">
                    <flux:modal.close><flux:button type="button" variant="ghost">Batal</flux:button></flux:modal.close>
                    @if ($bulkStep === 1)
                        <flux:button type="submit" variant="primary">Pilih Penerima</flux:button>
                    @else
                        <flux:button type="button" wire:loading.attr="disabled" wire:click="registerExternal('draft')">Simpan Draft</flux:button>
                        <flux:button type="button" wire:loading.attr="disabled" wire:click="registerExternal('reserved')">Reservasi Nomor</flux:button>
                        <flux:button type="submit" variant="primary">Terbitkan Dokumen</flux:button>
                    @endif
                </div>
            </form>
            @endif
        </flux:modal>
        @if ($batches)
            @include('livewire.reports.published-documents.batches')
        @endif
    @endcan

    <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        @if ($batchFilter)
            <div class="flex items-center justify-between border-b border-zinc-200 px-4 py-2 text-sm dark:border-zinc-800">
                <span>Menampilkan dokumen batch terpilih</span>
                <flux:button size="sm" wire:click="resetFilters">Tampilkan semua dokumen</flux:button>
            </div>
        @endif
        <div class="grid gap-3 border-b border-zinc-200 p-4 md:grid-cols-5 dark:border-zinc-800">
            <input wire:model.live.debounce.300ms="search" placeholder="Nomor, judul, jenis, kegiatan, kode, hash..." class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
            <select wire:model.live="documentType" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                <option value="">Semua jenis</option>
                @foreach ($documentTypes as $type => $label)
                    <option value="{{ $type }}">{{ $label }}</option>
                @endforeach
            </select>
            <select wire:model.live="status" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                <option value="">Semua status</option>
                <option value="valid">Valid</option>
                <option value="pending">Menunggu persetujuan</option>
                <option value="superseded">Versi Lama</option>
                <option value="revoked">Dicabut</option>
                <option value="reserved">Reservasi</option>
                <option value="draft">Draft</option>
                <option value="cancelled">Dibatalkan</option>
            </select>
            <input type="date" wire:model.live="dateFrom" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
            <input type="date" wire:model.live="dateTo" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950">
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-zinc-50 text-left text-xs uppercase text-zinc-500 dark:bg-zinc-950/60">
                    <tr>
                        <th class="px-4 py-3">Dokumen</th>
                        <th class="px-4 py-3">Nomor / Periode</th>
                        <th class="px-4 py-3">Diterbitkan</th>
                        <th class="px-4 py-3">Verifikasi</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Arsip</th>
                        <th class="px-4 py-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @forelse ($documents as $document)
                        @php
                            $closure = $document->closure;
                            $publicStatus = $document->publicStatus();
                        @endphp
                        <tr wire:key="published-document-{{ $document->id }}">
                            <td class="px-4 py-4 align-top">
                                <div class="font-medium">{{ $document->documentTypeLabel() }} <span class="text-xs text-zinc-500">· Rev. {{ $document->revision ?? 1 }}</span></div>
                                <div class="mt-1 max-w-sm text-xs text-zinc-500">{{ $document->publicTitle() }}</div>
                                @if ($document->registry_status)
                                    <div class="mt-1 text-xs text-zinc-500">{{ $document->document_batch_id ? 'Registrasi Eksternal · Penerbitan Massal' : 'Registrasi Eksternal' }}</div>
                                    @if (filled(data_get($document->metadata, 'event_name')))
                                        <div class="mt-1 text-xs text-zinc-500">{{ data_get($document->metadata, 'event_name') }}</div>
                                    @endif
                                @endif
                            </td>
                            <td class="px-4 py-4 align-top">
                                @if ($document->document_number)
                                    <div class="font-medium">{{ $document->document_number }}</div>
                                @elseif ($closure)
                                    <div>{{ $closure->academicYear?->name ?? '-' }} · {{ $closure->semester?->name ?? '-' }}</div>
                                    <div class="text-xs text-zinc-500">Snapshot v{{ $closure->version ?? '-' }}</div>
                                @else
                                    -
                                @endif
                            </td>
                            <td class="px-4 py-4 align-top">
                                {{ $document->issued_at?->format('d/m/Y H:i') ?? '-' }}
                                <div class="mt-1 text-xs text-zinc-500">{{ $document->issuer?->name ?? '-' }}</div>
                            </td>
                            <td class="px-4 py-4 align-top">
                                <code class="block max-w-[180px] truncate text-xs" title="{{ $document->code }}">{{ $document->code }}</code>
                                <div class="mt-1 text-xs text-zinc-500">{{ number_format($document->verification_count) }} kali</div>
                            </td>
                            <td class="px-4 py-4 align-top">
                                @if ($publicStatus === 'valid')
                                    <span class="rounded-full bg-green-100 px-2.5 py-1 text-xs font-medium text-green-700 dark:bg-green-950 dark:text-green-300">Valid</span>
                                @elseif ($publicStatus === 'pending')
                                    <span class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-700 dark:bg-amber-950 dark:text-amber-300">Menunggu persetujuan</span>
                                @elseif ($publicStatus === 'superseded')
                                    <span class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-700 dark:bg-amber-950 dark:text-amber-300">Versi Lama</span>
                                @elseif (in_array($publicStatus, ['limited', 'invalid'], true))
                                    <span class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-700 dark:bg-amber-950 dark:text-amber-300">{{ $publicStatus === 'limited' ? 'Berlaku terbatas' : 'Tidak berlaku' }}</span>
                                @elseif (in_array($publicStatus, ['draft', 'reserved', 'cancelled'], true))
                                    <span class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-700 dark:bg-amber-950 dark:text-amber-300">{{ match ($publicStatus) { 'reserved' => 'Reservasi', 'cancelled' => 'Dibatalkan', default => 'Draft' } }}</span>
                                @else
                                    <span class="rounded-full bg-red-100 px-2.5 py-1 text-xs font-medium text-red-700 dark:bg-red-950 dark:text-red-300">Dicabut</span>
                                    @if ($document->revocation_reason)
                                        <div class="mt-2 max-w-xs text-xs text-zinc-500">{{ $document->revocation_reason }}</div>
                                    @endif
                                @endif
                            </td>
                            <td class="px-4 py-4 align-top text-xs text-zinc-500">
                                {{ $document->hasArchivedPdf() ? 'Tersedia' : 'Belum ada' }}
                            </td>
                            <td class="px-4 py-4 text-right align-top">
                                <div class="flex flex-wrap justify-end gap-2">
                                    @can('documents.approve')
                                        @if ($publicStatus === 'pending' && $document->hasArchivedPdf() && in_array(auth()->id(), $document->pendingSignatoryIds(), true))
                                            <flux:button size="sm" variant="primary" wire:click="approve({{ $document->id }})" wire:confirm="Pastikan Anda telah membaca PDF. Setujui dokumen ini sebagai penandatangan?">Setujui dokumen</flux:button>
                                        @endif
                                    @endcan
                                    <a href="{{ route('reports.published-documents.show', ['code' => $document->code]) }}" wire:navigate class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-medium dark:border-zinc-700">Detail</a>
                                    @if (! $document->isRevoked() && $document->hasArchivedPdf())
                                        @can('reports.export')
                                            <a href="{{ route('reports.published-documents.download', ['code' => $document->code, 'review' => 1]) }}" class="rounded-lg bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white dark:bg-white dark:text-zinc-900" target="_blank" rel="noopener noreferrer">Lihat PDF</a>
                                        @endcan
                                    @endif
                                    @if ($document->registry_status === null || $document->external_number !== null)
                                        <a href="{{ route('reports.verify', ['code' => $document->code]) }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-medium dark:border-zinc-700">Verifikasi</a>
                                    @endif
                                    @can('report_verifications.manage')
                                        @if (in_array($publicStatus, ['draft', 'reserved'], true) && ! $document->document_batch_id)
                                            @if ($publicStatus === 'draft')
                                                <flux:button size="sm" wire:click="transitionExternal({{ $document->id }}, 'reserved')">Reservasi</flux:button>
                                            @endif
                                            <flux:button size="sm" variant="primary" wire:click="transitionExternal({{ $document->id }}, 'issued')" wire:confirm="Terbitkan dokumen ini?">Terbitkan</flux:button>
                                            <details class="text-left">
                                                <summary class="cursor-pointer rounded-lg border border-zinc-300 px-3 py-1.5 text-xs dark:border-zinc-700">Batalkan</summary>
                                                <div class="mt-2 w-56 space-y-2">
                                                    <flux:textarea label="Alasan pembatalan" wire:model="registryCancellationReason" rows="2" />
                                                    <flux:error name="registryCancellationReason" />
                                                    <flux:button size="sm" variant="danger" wire:click="transitionExternal({{ $document->id }}, 'cancelled')">Konfirmasi pembatalan</flux:button>
                                                </div>
                                            </details>
                                        @elseif (! in_array($publicStatus, ['draft', 'reserved', 'revoked', 'cancelled'], true))
                                            <button type="button" wire:click="startRevoke({{ $document->id }})" class="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-medium text-red-700 dark:border-red-800 dark:text-red-300">Cabut</button>
                                        @endif
                                    @endcan
                                </div>
                            </td>
                        </tr>
                        @if ($revokeId === $document->id)
                            <tr>
                                <td colspan="7" class="bg-red-50/70 px-4 py-4 dark:bg-red-950/20">
                                    <div class="max-w-3xl space-y-3">
                                        <div class="font-medium text-red-800 dark:text-red-300">Cabut Dokumen</div>
                                        <p class="text-xs text-red-700 dark:text-red-400">QR tidak dihapus. Saat dipindai, status dokumen akan menjadi Dicabut agar histori penerbitan tetap dapat diverifikasi.</p>
                                        <textarea wire:model="revocationReason" rows="3" class="w-full rounded-lg border border-red-300 bg-white px-3 py-2 text-sm dark:border-red-800 dark:bg-zinc-950" placeholder="Tuliskan alasan pencabutan dokumen..."></textarea>
                                        @error('revocationReason') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                                        <div class="flex gap-2">
                                            <button type="button" wire:click="revoke" wire:confirm="Cabut dokumen ini? QR lama akan tetap dapat diverifikasi dengan status Dicabut." class="rounded-lg bg-red-700 px-4 py-2 text-sm font-medium text-white">Konfirmasi Cabut</button>
                                            <button type="button" wire:click="cancelRevoke" class="rounded-lg border border-zinc-300 px-4 py-2 text-sm dark:border-zinc-700">Batal</button>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="7" class="px-4 py-12 text-center text-zinc-500">Belum ada dokumen terbit yang sesuai dengan filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($documents->hasPages())
            <div class="border-t border-zinc-200 px-4 py-4 dark:border-zinc-800">{{ $documents->links() }}</div>
        @endif
    </section>
</div>
