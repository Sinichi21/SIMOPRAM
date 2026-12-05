<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading size="lg">{{ $tab === 'awards' ? 'Penghargaan' : 'Rekap Gabungan & Peringkat' }}</flux:heading>
        @if ($canCreate)<flux:button icon="plus" wire:click="newRecap">Tambah rekap</flux:button>@endif
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead><tr><th>Nama rekap</th><th>Form</th><th>Metode</th><th>Status</th><th>Aksi</th></tr></thead>
            <tbody>
                @forelse ($recaps as $item)
                    <tr wire:key="recap-{{ $item->id }}">
                        <td>{{ $item->name }}</td><td>{{ count($item->configuration['forms']) }}</td>
                        <td>{{ $item->configuration['method'] === 'weighted' ? 'Berbobot' : 'Rata-rata' }}</td>
                        <td>{{ $item->published_at ? 'Dipublikasikan' : ($item->snapshot ? 'Final' : 'Draft') }}</td>
                        <td><flux:button size="sm" wire:click="selectRecap({{ $item->id }})">Lihat</flux:button></td>
                    </tr>
                @empty
                    <tr><td colspan="5">Belum ada konfigurasi rekap.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($editing)
        <form wire:submit="saveRecap" class="space-y-4 rounded-xl border border-zinc-200 p-4">
            <flux:heading>Konfigurasi rekap</flux:heading>
            <flux:input wire:model="name" label="Nama rekap" required />
            <flux:textarea wire:model="description" label="Deskripsi" rows="2" />
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:select wire:model.live="method" label="Metode">
                    <flux:select.option value="mean">Rata-rata sederhana</flux:select.option>
                    <flux:select.option value="weighted">Rata-rata berbobot</flux:select.option>
                </flux:select>
                <flux:select wire:model.live="missing" label="Nilai belum lengkap">
                    <flux:select.option value="complete">Keluarkan dari peringkat</flux:select.option>
                    <flux:select.option value="available">Hitung dari nilai yang tersedia</flux:select.option>
                </flux:select>
            </div>
            <fieldset class="space-y-2">
                <legend class="font-semibold">Form sumber</legend>
                @foreach ($forms->groupBy('activity_id') as $sourceForms)
                    <p class="mt-2 font-medium">{{ $sourceForms->first()->activity?->title }}</p>
                    @foreach ($sourceForms as $form)
                    <div wire:key="recap-source-{{ $form->id }}" class="grid items-center gap-2 sm:grid-cols-3">
                        <flux:checkbox wire:model.live="selectedForms" :value="(string) $form->id" :label="$form->title" />
                        @if (in_array((string) $form->id, $this->selectedForms))
                            @if ($method === 'weighted')<flux:input wire:model.live.blur="weights.{{ $form->id }}" type="number" min="0" max="100" step="0.01" label="Bobot (%)" />@endif
                            <flux:input wire:model.live.blur="priority.{{ $form->id }}" type="number" min="1" label="Urutan pemecah seri (opsional)" />
                        @endif
                    </div>
                    @endforeach
                @endforeach
                @if ($method === 'weighted')
                    <p class="text-sm">Total bobot {{ collect($this->weights)->only($this->selectedForms)->sum() }}%. Finalisasi memerlukan total tepat 100%.</p>
                @endif
            </fieldset>
            @php($manualTargets = $formRows->only($this->selectedForms)->flatten(1)->where('manual', true))
            @if ($manualTargets->isNotEmpty())
                <details class="space-y-2 rounded-lg border border-zinc-200 p-3">
                    <summary class="cursor-pointer font-medium">Pemetaan peserta manual antarform</summary>
                    @foreach ($formRows->only($this->selectedForms) as $formId => $targetRows)
                        @foreach (collect($targetRows)->where('manual', true) as $target)
                            <flux:select wire:model.live="mapping.{{ $target['target_id'] }}" :label="$forms->firstWhere('id', $formId)->title.' · '.$target['name'].' #'.$target['target_id']">
                                <flux:select.option value="">Gunakan identitas sendiri</flux:select.option>
                                @foreach ($manualTargets->where('target_id', '!=', $target['target_id']) as $reference)
                                    <flux:select.option :value="$reference['target_id']">{{ $reference['name'] }} #{{ $reference['target_id'] }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endforeach
                    @endforeach
                </details>
            @endif
            @if ($preview && $preview['rows'] !== [])
                <details class="space-y-2 rounded-lg border border-zinc-200 p-3">
                    <summary class="cursor-pointer font-medium">Diskualifikasi dalam rekap ini</summary>
                    @foreach ($preview['rows'] as $row)
                        <flux:checkbox wire:model.live="disqualified" :value="$row['key']" :label="$row['name'].' · '.$row['key']" />
                    @endforeach
                </details>
                <details class="space-y-2 rounded-lg border border-zinc-200 p-3">
                    <summary class="cursor-pointer font-medium">Penetapan manual untuk nilai seri</summary>
                    <flux:input wire:model="tieReason" label="Alasan penetapan urutan" />
                    @foreach ($preview['rows'] as $row)
                        <flux:input wire:model="manual.{{ $row['key'] }}" type="number" min="1" :label="'Prioritas '.$row['name'].' · '.$row['key']" />
                    @endforeach
                </details>
            @endif
            <fieldset class="space-y-3">
                <legend class="font-semibold">Penghargaan</legend>
                <flux:checkbox wire:model="allowMultiple" label="Peserta boleh mendapat lebih dari satu penghargaan" />
                @foreach ($awards as $index => $award)
                    <div wire:key="award-config-{{ $index }}" class="space-y-2 rounded-lg border border-zinc-200 p-3">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <flux:input label="Nama penghargaan" wire:model="awards.{{ $index }}.name" />
                            <flux:input label="Jumlah penerima" type="number" min="1" wire:model="awards.{{ $index }}.count" />
                            <flux:select label="Sumber" wire:model.live="awards.{{ $index }}.form">
                                <flux:select.option value="">Rekap gabungan</flux:select.option>
                                @foreach ($forms->whereIn('id', $this->selectedForms) as $form)<flux:select.option :value="$form->id">{{ $form->title }}</flux:select.option>@endforeach
                            </flux:select>
                            @if ($award['form'] ?? null)
                                <flux:select label="Kriteria" wire:model="awards.{{ $index }}.criterion">
                                    <flux:select.option value="">Peringkat form</flux:select.option>
                                    @foreach ($forms->firstWhere('id', $award['form'])?->criteria ?? [] as $criterion)
                                        <flux:select.option :value="$criterion->id">{{ $criterion->name }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            @endif
                        </div>
                        @if ($preview && $preview['rows'] !== [])
                            <flux:select label="Tetapkan penerima manual bila diperlukan" wire:model="awards.{{ $index }}.recipients" multiple>
                                @foreach ($preview['rows'] as $row)<flux:select.option :value="$row['key']">{{ $row['name'] }} · {{ $row['key'] }}</flux:select.option>@endforeach
                            </flux:select>
                        @endif
                        <flux:button size="sm" type="button" wire:click="removeAward({{ $index }})">Hapus konfigurasi penghargaan</flux:button>
                    </div>
                @endforeach
                <flux:button type="button" wire:click="addAward">Tambah penghargaan</flux:button>
            </fieldset>
            @if ($errors->any())<ul class="list-disc ps-5 text-sm text-red-600 dark:text-red-400">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
            <flux:button type="submit" variant="primary">Simpan konfigurasi</flux:button>
        </form>
    @endif

    @if ($previewError)<p class="text-sm text-amber-700 dark:text-amber-300">{{ $previewError }}</p>@endif
    @if ($preview)
        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-zinc-200 pt-4">
            <div>
                <flux:heading>{{ $editing ? $name : $recap?->name }}</flux:heading>
                <p class="text-sm">{{ $preview['configuration']['method'] === 'weighted' ? 'Rata-rata berbobot' : 'Rata-rata sederhana' }} · {{ $preview['mode'] === 'team' ? 'Kelompok' : 'Individu' }}</p>
            </div>
            @if ($recap && ! $editing)
                <div class="flex flex-wrap gap-2">
                    @if ($global || auth()->user()->can('reports.export'))<flux:button size="sm" data-file-preview wire:click="export">Ekspor CSV</flux:button>@endif
                    @if ($canUpdate && ! $recap->snapshot)<flux:button size="sm" wire:click="editRecap">Edit konfigurasi</flux:button>@endif
                    @if ($canPublish && ! $recap->snapshot)
                        <flux:button size="sm" variant="primary" :data-autosave-confirm="$global ? null : (json_encode($forms->whereIn('id', array_keys($recap->configuration['forms'] ?? []))->where('is_special', false)->map(fn ($form) => \App\Support\AutosaveChanges::scope('activity', $form->id))->values()))" wire:click="finalize" wire:confirm="Finalisasi rekap dan simpan snapshot hasil?">Finalisasi</flux:button>
                    @elseif ($canPublish)
                        <flux:button size="sm" :data-autosave-confirm="! $global && ! $recap->published_at ? json_encode($forms->whereIn('id', array_keys($recap->configuration['forms'] ?? []))->where('is_special', false)->map(fn ($form) => \App\Support\AutosaveChanges::scope('activity', $form->id))->values()) : null" wire:click="publishRecap({{ $recap->published_at ? 'false' : 'true' }})" wire:confirm="Ubah publikasi rekap ini?">{{ $recap->published_at ? 'Tarik publikasi' : 'Publikasikan rekap' }}</flux:button>
                    @endif
                </div>
            @endif
        </div>
        @if ($tab === 'recaps')
            <div class="grid gap-3 sm:grid-cols-3">
                <flux:input label="Cari peserta" wire:model.live.debounce.250ms="search" />
                <flux:select label="Kelengkapan" wire:model.live="resultFilter">
                    <flux:select.option value="">Semua</flux:select.option><flux:select.option value="ranked">Masuk peringkat</flux:select.option><flux:select.option value="unranked">Belum masuk peringkat</flux:select.option>
                </flux:select>
                <flux:select label="Urutan" wire:model.live="sort">
                    <flux:select.option value="rank">Peringkat</flux:select.option><flux:select.option value="name">Nama peserta</flux:select.option>
                </flux:select>
            </div>
            <div class="max-h-[65vh] overflow-auto">
                <table class="w-full text-left">
                    <thead class="sticky top-0 z-10"><tr><th>Peringkat</th><th>Peserta</th>@foreach ($preview['forms'] as $form)<th>{{ $form['title'] }} @if ($preview['configuration']['method'] === 'weighted') ({{ $form['weight'] }}%) @endif</th>@endforeach<th>Kelengkapan</th><th>Nilai akhir</th><th>Status</th><th>Penghargaan</th><th>Detail</th></tr></thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr wire:key="result-{{ $row['key'] }}">
                                <td>{{ $row['rank'] ?? '—' }}</td><td>{{ $row['name'] }}</td>
                                @foreach ($preview['forms'] as $formId => $form)<td>{{ ($row['disqualified'] ?? false) ? 'Diskualifikasi' : ($row['scores'][$formId] ?? (array_key_exists($formId, $row['scores']) ? 'Belum dinilai' : 'Tidak ikut')) }}</td>@endforeach
                                <td>{{ $row['complete'] }}/{{ count($preview['forms']) }}</td><td>{{ $row['score'] ?? '—' }}</td>
                                <td>{{ $row['rank'] === null ? 'Belum masuk peringkat' : ($recap?->snapshot ? 'Final' : 'Sementara') }}</td>
                                <td>{{ collect($preview['awards'])->filter(fn ($award) => collect($award['winners'])->contains('key', $row['key']))->pluck('name')->implode(', ') ?: '—' }}</td>
                                <td>
                                    <details>
                                        <summary class="cursor-pointer">Rincian</summary>
                                        <p>Skala 0–100. {{ $preview['configuration']['missing'] === 'complete' ? 'Semua form wajib lengkap.' : 'Pembagi mengikuti nilai yang tersedia.' }}</p>
                                        @foreach ($preview['forms'] as $formId => $form)
                                            @if (isset($row['scores'][$formId]))
                                                <p>{{ $form['title'] }} {{ $row['scores'][$formId] }} @if ($preview['configuration']['method'] === 'weighted') × {{ $form['weight'] }}% @endif</p>
                                            @endif
                                        @endforeach
                                        @if ($row['members'] !== [])<p>Anggota {{ implode(', ', array_column($row['members'], 'name')) }}</p>@endif
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ 8 + count($preview['forms']) }}">Tidak ada peserta yang cocok.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $rows->links() }}
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead><tr><th>Penghargaan</th><th>Sumber</th><th>Penerima</th><th>Dokumen</th></tr></thead>
                    <tbody>
                        @forelse ($preview['awards'] as $index => $award)
                            <tr wire:key="award-result-{{ $index }}">
                                <td>{{ $award['name'] }}</td><td>{{ $preview['forms'][$award['form'] ?? '']['title'] ?? 'Rekap gabungan' }}</td>
                                <td>{{ $award['conflict'] ? 'Perlu penetapan' : (collect($award['winners'])->pluck('name')->implode(', ') ?: 'Belum ditetapkan') }}</td>
                                <td>
                                    @if ($recap?->snapshot && ((! $global && auth()->user()->can('report_verifications.manage')) || ($global && $activity->organizer_school_id)))
                                        @if ($preview['mode'] === 'individual' && count($award['winners']) > 1 && count($award['winners']) <= $awardIssuanceLimit)
                                            <flux:button size="sm" :href="route('reports.published-documents.index', ['assessmentRecap' => $recap->id, 'award' => $index, 'winner' => 'all'])">Buat piagam semua penerima</flux:button>
                                        @endif
                                        @foreach ($award['winners'] as $winner)
                                            <flux:button size="sm" :href="route('reports.published-documents.index', ['assessmentRecap' => $recap->id, 'award' => $index, 'winner' => $winner['key']])">Buat piagam {{ $winner['name'] }}</flux:button>
                                        @endforeach
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4">Belum ada penghargaan untuk rekap ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
        @if ($recap?->snapshot && ! $editing && $canPublish)
            <form wire:submit="reopen" class="flex flex-wrap items-end gap-2">
                <flux:input wire:model="reason" label="Alasan koreksi" required />
                <flux:button type="submit" wire:confirm="Buka rekap untuk koreksi dan simpan versi sebelumnya?">Buka kembali</flux:button>
            </form>
        @endif
        @if ($recap?->history)
            <details><summary class="cursor-pointer font-medium">Riwayat finalisasi ({{ count($recap->history) }})</summary>
                @foreach ($recap->history as $version)
                    <p class="text-sm">Versi {{ $version['snapshot']['version'] }} · {{ $version['reason'] }}</p>
                    @if (! empty($version['awards_published_at']))
                        <p class="text-sm">Penghargaan yang ditarik {{ implode(', ', array_column($version['snapshot']['awards'], 'name')) }}</p>
                    @endif
                @endforeach
            </details>
        @endif
        @if ($affected->isNotEmpty())
            <div><p class="font-medium">Dokumen terbit terkait koreksi</p>
                @foreach ($affected as $document)<a class="block underline" href="{{ route('reports.published-documents.show', $document->code) }}">{{ $document->title }}</a>@endforeach
            </div>
        @endif
    @endif
</div>
