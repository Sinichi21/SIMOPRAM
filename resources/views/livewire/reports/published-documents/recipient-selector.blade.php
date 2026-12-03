<div class="space-y-4">
    <div class="flex flex-wrap gap-2">
        <flux:button type="button" :variant="$recipientTab === 'registered' ? 'primary' : 'ghost'" wire:click="$set('recipientTab', 'registered')">Terdaftar di SIMPRAM</flux:button>
        <flux:button type="button" :variant="$recipientTab === 'external' ? 'primary' : 'ghost'" wire:click="$set('recipientTab', 'external')">Penerima eksternal</flux:button>
        @if ($bulkStep === 0)
            <flux:button type="button" :variant="$recipientTab === 'organization' ? 'primary' : 'ghost'" wire:click="$set('recipientTab', 'organization')">Organisasi / instansi</flux:button>
        @endif
    </div>
    @if ($bulkCandidates)
        <flux:input label="Cari peserta didik atau pembina aktif" wire:model.live.debounce.300ms="bulkSearch" />
        <details>
            <summary class="cursor-pointer text-sm font-medium">Filter penerima</summary>
            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <flux:select label="Keanggotaan" wire:model.live="bulkMembership">
                    <flux:select.option value="">Semua keanggotaan</flux:select.option>
                    <flux:select.option value="student">Peserta didik</flux:select.option>
                    <flux:select.option value="coach">Pembina</flux:select.option>
                </flux:select>
                <flux:select label="Status keanggotaan" wire:model.live="bulkMembershipStatus">
                    <flux:select.option value="active">Aktif</flux:select.option>
                    <flux:select.option value="inactive">Tidak aktif</flux:select.option>
                    <flux:select.option value="">Semua status</flux:select.option>
                </flux:select>
                @foreach ([
                    ['Kelas', 'bulkClassroom', $bulkClassrooms],
                    ['Golongan', 'bulkLevel', $bulkLevels],
                    ['Satuan / unit', 'bulkUnit', $bulkUnits],
                    ['Gugus depan / grup', 'bulkGroup', $bulkGroups],
                    ['Kegiatan sekolah', 'bulkActivity', $bulkActivities],
                ] as [$filterLabel, $filterProperty, $filterOptions])
                    @continue($filterProperty === 'bulkActivity' && $filterOptions->isEmpty())
                    <flux:select :label="$filterLabel" wire:model.live="{{ $filterProperty }}">
                        <flux:select.option value="">Semua</flux:select.option>
                        @foreach ($filterOptions as $value => $name)
                            <flux:select.option value="{{ $value }}">{{ $name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endforeach
            </div>
        </details>
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <span>{{ $bulkCandidates->total() }} anggota ditemukan</span>
            <flux:button type="button" size="sm" wire:click="resetRecipientFilters">Reset Filter</flux:button>
        </div>
        <p wire:loading wire:target="bulkSearch,bulkClassroom,bulkLevel,bulkUnit,bulkGroup,bulkActivity,bulkMembership,bulkMembershipStatus" role="status">Memuat hasil…</p>
        @if ($bulkCandidates->total())
            <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-left text-sm">
                    <thead><tr><th class="p-2">Pilih</th><th class="p-2">Nama</th><th class="p-2">Keanggotaan</th><th class="p-2">Golongan</th><th class="p-2">Kelas / Jabatan</th><th class="p-2">Satuan</th></tr></thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach ($bulkCandidates as $person)
                            @php($key = $person->identity_type.':'.$person->identity_id)
                            <tr wire:key="recipient-{{ $key }}">
                                <td class="p-2"><input type="checkbox" aria-label="Pilih {{ $person->name }}" wire:click="toggleRecipient('{{ $key }}')" wire:loading.attr="disabled" @checked(in_array($key, $bulkPersonIds, true))></td>
                                <td class="p-2">{{ $person->name }}</td>
                                <td class="p-2">{{ $person->membership === 'student' ? 'Peserta didik' : 'Pembina' }} · {{ $person->active ? 'Aktif' : 'Tidak aktif' }}</td>
                                <td class="p-2">{{ $person->level_name ?: '—' }}</td>
                                <td class="p-2">{{ $person->class_name ?: '—' }}</td>
                                <td class="p-2">{{ $person->unit_name ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($bulkCandidates->hasPages())
                <nav aria-label="Halaman penerima" class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-sm text-zinc-500">Halaman {{ $bulkCandidates->currentPage() }} dari {{ $bulkCandidates->lastPage() }}</span>
                    <div class="flex flex-wrap gap-2">
                        <flux:button type="button" size="sm" wire:click="previousPage('recipientsPage')" wire:loading.attr="disabled" :disabled="$bulkCandidates->onFirstPage()">Sebelumnya</flux:button>
                        <flux:button type="button" size="sm" wire:click="nextPage('recipientsPage')" wire:loading.attr="disabled" :disabled="! $bulkCandidates->hasMorePages()">Berikutnya</flux:button>
                    </div>
                </nav>
            @endif
            <flux:button type="button" size="sm" wire:click="addVisibleRecipients">Pilih Semua Halaman Ini</flux:button>
            <flux:button type="button" size="sm" wire:click="addFilteredBulkRecipients">Pilih Semua Hasil Filter</flux:button>
        @else
            <p class="text-sm text-zinc-500">Tidak ada anggota yang sesuai dengan filter.</p>
        @endif
    @elseif ($recipientTab === 'external')
        <flux:textarea label="Nama penerima eksternal" placeholder="Masukkan satu nama per baris" wire:model="externalInput" rows="4" />
        <flux:button type="button" wire:click="addExternalRecipients">Tambahkan penerima eksternal</flux:button>
    @elseif ($bulkStep === 0)
        <flux:input label="Nama organisasi atau instansi" wire:model.live.blur="registry.organization" />
        <div class="grid gap-3 sm:grid-cols-2">
            <flux:input label="Nama pejabat atau kontak (opsional)" wire:model="registry.organization_contact" />
            <flux:input label="Jabatan tujuan (opsional)" wire:model="registry.organization_position" />
        </div>
        <flux:textarea label="Alamat organisasi (opsional)" wire:model="registry.organization_address" rows="2" />
    @endif
    <flux:error name="bulkPersonIds" />
    <flux:error name="bulkExternalNames" />
    <flux:error name="externalInput" />
    <div class="border-t border-zinc-200 pt-3 dark:border-zinc-700">
        <div class="flex items-center justify-between gap-2">
            <flux:heading>Penerima terpilih ({{ $selectedCount }})</flux:heading>
            @if ($selectedCount)
                <flux:button type="button" size="sm" variant="ghost" wire:click="clearRecipients">Hapus semua</flux:button>
            @endif
        </div>
        <p class="text-sm text-zinc-600 dark:text-zinc-400" role="status">
            {{ $bulkStep === 0 || $bulkMode === 'collective' ? 'Kolektif' : 'Perorangan' }} · {{ number_format($selectedCount, 0, ',', '.') }} dari {{ number_format($recipientLimit, 0, ',', '.') }} penerima
        </p>
        @if ($selectedCount === 0)
            <p class="mt-2 text-sm text-zinc-500">Belum ada penerima yang dipilih.</p>
        @endif
        <ul class="max-h-48 divide-y divide-zinc-200 overflow-auto dark:divide-zinc-800">
            @foreach ($bulkSelected as $person)
                @php($key = $person->identity_type.':'.$person->identity_id)
                <li class="flex items-center justify-between gap-2 py-1 text-sm" wire:key="selected-{{ $key }}">
                    <span>{{ $person->name }} · {{ implode(' · ', array_filter([$person->membership === 'student' ? 'Peserta didik' : 'Pembina', $person->level_name, $person->class_name, $person->unit_name])) }}</span>
                    <flux:button type="button" size="sm" variant="ghost" wire:click="removeBulkRecipient('{{ $key }}')">Hapus</flux:button>
                </li>
            @endforeach
            @foreach ($externalSelected as $index => $name)
                <li class="flex items-center justify-between gap-2 py-1 text-sm" wire:key="external-recipient-{{ sha1($name) }}">
                    <span>{{ $name }} · Eksternal</span>
                    <flux:button type="button" size="sm" variant="ghost" wire:click="removeExternalRecipient({{ $index }})">Hapus</flux:button>
                </li>
            @endforeach
            @if (filled($registry['organization'] ?? null))
                <li class="py-2 text-sm">{{ $registry['organization'] }} · Organisasi</li>
            @endif
        </ul>
        @if ($selectedLastPage > 1)
            <nav aria-label="Halaman penerima terpilih" class="mt-2 flex flex-wrap items-center justify-between gap-2">
                <span class="text-sm text-zinc-500">Halaman {{ $selectedPage }} dari {{ $selectedLastPage }}</span>
                <div class="flex gap-2">
                    <flux:button type="button" size="sm" wire:click="setPage({{ $selectedPage - 1 }}, 'selectedRecipientsPage')" :disabled="$selectedPage === 1">Sebelumnya</flux:button>
                    <flux:button type="button" size="sm" wire:click="setPage({{ $selectedPage + 1 }}, 'selectedRecipientsPage')" :disabled="$selectedPage === $selectedLastPage">Berikutnya</flux:button>
                </div>
            </nav>
        @endif
        <p class="mt-2 rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-950">{{ $selectedMembershipCounts->get('student', 0) }} peserta didik · {{ $selectedMembershipCounts->get('coach', 0) }} pembina · {{ $selectedExternalCount }} eksternal @if (filled($registry['organization'] ?? null)) · 1 organisasi @endif</p>
    </div>
</div>
