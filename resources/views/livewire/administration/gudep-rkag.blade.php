<div class="mx-auto max-w-7xl space-y-6 px-4 py-5 sm:px-6 lg:py-8">
    @php
        $states = ['draft' => 'Draf', 'submitted' => 'Diajukan', 'returned' => 'Perlu perbaikan', 'approved' => 'Disetujui'];
        $canManage = auth()->user()->can('gudep.finance.manage');
        $canApprove = auth()->user()->can('gudep.finance.rkag.approve');
        $canExport = auth()->user()->can('reports.export');
        $canEdit = $canManage && $revision && in_array($revision->status, ['draft', 'returned'], true);
        $rupiah = fn ($amount) => 'Rp'.number_format((int) $amount, 0, ',', '.');
    @endphp
    <header class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ $plan?->title ?? 'Rencana Kegiatan dan Anggaran Gugus Depan' }}</flux:heading>
            @if ($plan)
                <flux:text>{{ $plan->scoutGroup->name }} · Tahun pelajaran {{ $plan->academicYear->name }} · Tahun anggaran {{ $plan->budget_year }}{{ $plan->semester ? ' · '.$plan->semester->name : '' }}</flux:text>
            @endif
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($plan)
                <flux:button wire:click="closePlan">Daftar RKAG</flux:button>
            @elseif ($canManage)
                <flux:button variant="primary" wire:click="$toggle('creating')">{{ $creating ? 'Tutup formulir' : 'Buat RKAG' }}</flux:button>
            @endif
            <flux:button :href="route('finance.index')" wire:navigate>Buku Kas</flux:button>
        </div>
    </header>

    @if (session('status'))
        <flux:callout variant="success" role="status">{{ session('status') }}</flux:callout>
    @endif
    @if ($errors->any())
        <div role="alert" class="space-y-1 rounded-lg border border-red-300 p-3 text-sm text-red-700 dark:border-red-900 dark:text-red-300">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    @if (! $plan)
        @if ($creating && $canManage)
            <form wire:submit="createPlan" class="grid gap-4 rounded-xl border border-zinc-200 p-4 sm:grid-cols-3 dark:border-zinc-700">
                <flux:input wire:model="title" label="Nama RKAG" class="sm:col-span-2" required />
                <flux:input wire:model="budgetYear" label="Tahun anggaran" type="number" min="1900" max="2200" required />
                <flux:input wire:model="warningPercent" label="Ambang peringatan penyerapan (%)" type="number" min="1" max="100" placeholder="Opsional" />
                <flux:select wire:model.live="scoutGroupId" label="Gugus Depan">
                    <option value="">Pilih Gudep</option>
                    @foreach ($groups as $group)
                        <option value="{{ $group->id }}">{{ $group->name }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="academicYearId" label="Tahun pelajaran">
                    <option value="">Pilih tahun pelajaran</option>
                    @foreach ($years as $year)
                        <option value="{{ $year->id }}">{{ $year->name }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="semesterId" label="Semester">
                    <option value="">Semua semester</option>
                    @foreach ($semesters as $semester)
                        <option value="{{ $semester->id }}">{{ $semester->name }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="scoutLevelId" label="Golongan">
                    <option value="">Semua golongan</option>
                    @foreach ($levels as $level)
                        <option value="{{ $level->id }}">{{ $level->name }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="formationId" label="Satuan / formasi">
                    <option value="">Seluruh Gudep</option>
                    @foreach ($formations as $formation)
                        <option value="{{ $formation->id }}">{{ $formation->name }}{{ $formation->gender ? ' · '.$formation->gender : '' }}</option>
                    @endforeach
                </flux:select>
                <div class="self-end"><flux:button type="submit" variant="primary">Buat draf</flux:button></div>
            </form>
        @endif
        <div class="grid gap-3 sm:grid-cols-4">
            <flux:input wire:model.live.debounce.300ms="search" label="Cari RKAG" placeholder="Nama RKAG" />
            <flux:input wire:model.live.debounce.400ms="filterYear" label="Tahun anggaran" type="number" />
            <flux:select wire:model.live="filterGroup" label="Gugus Depan">
                <option value="">Semua Gudep</option>
                @foreach ($groups as $group)
                    <option value="{{ $group->id }}">{{ $group->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="sort" label="Urutan">
                <option value="latest">Tahun terbaru</option>
                <option value="title">Nama A–Z</option>
            </flux:select>
        </div>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead>
                    <tr><th scope="col">Nama RKAG</th><th scope="col">Tahun pelajaran</th><th scope="col">Tahun anggaran</th><th scope="col">Semester</th><th scope="col">Gudep</th><th scope="col" class="text-right">Anggaran awal</th><th scope="col" class="text-right">Anggaran disetujui</th><th scope="col">Status</th></tr>
                </thead>
                <tbody>
                    @forelse ($plans as $item)
                        <tr wire:key="plan-{{ $item->id }}">
                            <td><button type="button" wire:click="openPlan({{ $item->id }})" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">{{ $item->title }}</button></td>
                            <td>{{ $item->academicYear->name }}</td><td>{{ $item->budget_year }}</td><td>{{ $item->semester?->name ?? 'Semua' }}</td><td>{{ $item->scoutGroup->name }}</td>
                            <td class="text-right tabular-nums">{{ $item->initial_budget === null ? '—' : $rupiah($item->initial_budget) }}</td>
                            <td class="text-right tabular-nums">{{ $item->approvedRevision ? $rupiah($item->approvedRevision->planned_expense) : '—' }}</td>
                            <td><flux:badge size="sm">{{ $states[$item->latestRevision->status] }}</flux:badge></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-6 text-center">Belum ada RKAG pada lingkup ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $plans->links() }}
    @else
        <dl class="grid gap-4 border-y border-zinc-200 py-4 sm:grid-cols-4 dark:border-zinc-700">
            <div><dt class="text-sm">Anggaran disetujui</dt><dd class="text-xl font-semibold">{{ $approved ? $rupiah($approved->planned_expense) : '—' }}</dd></div>
            <div><dt class="text-sm">Realisasi kegiatan terkait</dt><dd class="text-xl font-semibold">{{ $rupiah($realization) }}</dd></div>
            <div><dt class="text-sm">Sisa anggaran</dt><dd class="text-xl font-semibold">{{ $approved ? $rupiah($approved->planned_expense - $realization) : '—' }}</dd></div>
            <div><dt class="text-sm">Status versi {{ $revision->version }}</dt><dd class="mt-1"><flux:badge :color="$revision->status === 'approved' ? 'green' : 'zinc'">{{ $states[$revision->status] }}</flux:badge></dd></div>
        </dl>
        @if ($approved && $realization > $approved->planned_expense)
            <flux:callout variant="danger" heading="Realisasi melebihi anggaran disetujui" />
        @elseif ($approved && $approved->planned_expense > 0 && $plan->warning_percent && 100 * $realization >= $plan->warning_percent * $approved->planned_expense)
            <flux:callout variant="warning" :heading="'Realisasi sudah mencapai ambang '.$plan->warning_percent.'%'" />
        @endif
        @if ($revision->review_notes && $revision->status === 'returned')
            <flux:callout variant="warning" heading="Catatan pemeriksa">{{ $revision->review_notes }}</flux:callout>
        @endif

        @if ($canEdit)
            <div class="grid items-end gap-3 sm:grid-cols-[1fr_1fr_auto]">
                <flux:select wire:model.live="programId" label="Program kerja sumber">
                    <option value="">Pilih program tahunan atau semester</option>
                    @foreach ($programs as $program)
                        <option value="{{ $program->id }}">{{ $program->title }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="programEntryIndex" label="Butir program" :disabled="!$programId">
                    <option value="">Pilih butir program</option>
                    @foreach ($programEntries as $index => $entry)
                        <option value="{{ $index }}">{{ $entry['description'] }}</option>
                    @endforeach
                </flux:select>
                <flux:button wire:click="importProgram" :disabled="$programEntryIndex === null">Ambil dari program</flux:button>
            </div>
        @endif

        <form wire:submit="save" class="space-y-4">
            @foreach (['income' => 'Rencana penerimaan', 'expense' => 'Rencana kegiatan dan pengeluaran'] as $direction => $heading)
                <section aria-label="{{ $heading }}" class="space-y-2">
                    <flux:heading size="lg">{{ $heading }}</flux:heading>
                    @forelse (collect($canEdit ? $entries : $revision->entries)->where('direction', $direction) as $index => $entry)
                        <details class="rounded-lg border border-zinc-200 dark:border-zinc-700" wire:key="entry-{{ $index }}-{{ $direction }}" @if($canEdit) open @endif>
                            <summary class="cursor-pointer px-3 py-2 font-medium">{{ $entry['description'] ?: 'Butir baru' }} <span class="float-right tabular-nums">{{ $rupiah($entry['amount'] ?? 0) }}</span></summary>
                            <div class="space-y-3 border-t border-zinc-200 p-3 dark:border-zinc-700">
                                @if ($canEdit)
                                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                        <flux:input wire:model="entries.{{ $index }}.description" label="Nama rencana" required />
                                        <flux:select wire:model.live="entries.{{ $index }}.direction" label="Jenis rencana">
                                            <option value="income">Penerimaan</option><option value="expense">Pengeluaran</option>
                                        </flux:select>
                                        <flux:select wire:model.live="entries.{{ $index }}.activity_id" label="Kegiatan aktual">
                                            <option value="">Belum ditautkan</option>
                                            @foreach ($activities as $activity)
                                                <option value="{{ $activity->id }}">{{ $activity->title }}{{ $activity->start_at ? ' · '.$activity->start_at->format('d/m/Y') : '' }}</option>
                                            @endforeach
                                        </flux:select>
                                        <flux:input wire:model="entries.{{ $index }}.funding_source" label="Sumber dana" />
                                        <flux:input wire:model="entries.{{ $index }}.category" label="Rekening / kategori" list="rkag-categories" />
                                        <div class="self-end"><flux:button size="sm" wire:click="removeEntry({{ $index }})">Hapus butir</flux:button></div>
                                    </div>
                                @else
                                    <flux:text>{{ $entry['funding_source'] ?: 'Sumber dana belum dicatat' }}{{ $entry['category'] ? ' · '.$entry['category'] : '' }}{{ $entry['activity_id'] && $activities->find($entry['activity_id']) ? ' · '.$activities->find($entry['activity_id'])->title : '' }}</flux:text>
                                @endif
                                @if ($direction === 'expense' && isset($allowedChildren[$entry['activity_id'] ?? '']) && $allowedChildren[$entry['activity_id']]->isNotEmpty())
                                    <fieldset class="grid gap-2 sm:grid-cols-2">
                                        <legend class="font-medium">Pembagian anggaran ke subkegiatan</legend>
                                        @foreach ($allowedChildren[$entry['activity_id']] as $budgetChild)
                                            @if ($canEdit)
                                                <flux:input type="number" min="0" wire:model="entries.{{ $index }}.subactivity_allocations.{{ $budgetChild->id }}" :label="$budgetChild->title.' (Rp)'" />
                                            @elseif (! empty($entry['subactivity_allocations'][$budgetChild->id]))
                                                <flux:text>{{ $budgetChild->title }} · {{ $rupiah($entry['subactivity_allocations'][$budgetChild->id]) }}</flux:text>
                                            @endif
                                        @endforeach
                                    </fieldset>
                                @endif
                                @if ($entry['components'] !== [])
                                    <div class="overflow-x-auto">
                                        <table class="w-full text-sm">
                                            <thead><tr><th scope="col">Kebutuhan</th><th scope="col">Volume</th><th scope="col">Satuan</th><th scope="col">Frekuensi</th><th scope="col">Harga satuan</th><th scope="col">{{ $canEdit ? 'Aksi' : 'Jumlah' }}</th></tr></thead>
                                            <tbody>
                                                @foreach ($entry['components'] as $line => $component)
                                                    <tr wire:key="component-{{ $index }}-{{ $line }}">
                                                        @if ($canEdit)
                                                            <td><flux:input wire:model="entries.{{ $index }}.components.{{ $line }}.description" aria-label="Kebutuhan" required /></td>
                                                            <td><flux:input wire:model="entries.{{ $index }}.components.{{ $line }}.volume" aria-label="Volume" type="number" min="1" required /></td>
                                                            <td><flux:input wire:model="entries.{{ $index }}.components.{{ $line }}.unit" aria-label="Satuan" required /></td>
                                                            <td><flux:input wire:model="entries.{{ $index }}.components.{{ $line }}.frequency" aria-label="Frekuensi" type="number" min="1" placeholder="1" /></td>
                                                            <td><flux:input wire:model="entries.{{ $index }}.components.{{ $line }}.unit_price" aria-label="Harga satuan" type="number" min="0" required /></td>
                                                            <td><flux:button size="sm" wire:click="removeComponent({{ $index }}, {{ $line }})">Hapus</flux:button></td>
                                                        @else
                                                            <td>{{ $component['description'] }}</td><td>{{ $component['volume'] }}</td><td>{{ $component['unit'] }}</td><td>{{ $component['frequency'] ?? 1 }}</td><td>{{ $rupiah($component['unit_price']) }}</td><td>{{ $rupiah($component['subtotal']) }}</td>
                                                        @endif
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                                @if ($canEdit)
                                    <flux:button size="sm" wire:click="addComponent({{ $index }})">Tambah rincian</flux:button>
                                @endif
                            </div>
                        </details>
                    @empty
                        <flux:text>Belum ada butir.</flux:text>
                    @endforelse
                </section>
            @endforeach
            @if ($canEdit)
                <datalist id="rkag-categories">
                    @foreach ($categories as $category)
                        <option value="{{ $category }}"></option>
                    @endforeach
                </datalist>
                <flux:button wire:click="addEntry">Tambah rencana</flux:button>
                <flux:textarea wire:model="notes" label="Dasar penyusunan dan catatan" rows="3" />
                <flux:button type="submit" variant="primary">Simpan rincian</flux:button>
            @elseif ($revision->notes)
                <p class="whitespace-pre-line text-sm">{{ $revision->notes }}</p>
            @endif
        </form>
        @if ($linkedExpenses->isNotEmpty())
            <section class="space-y-3">
                <flux:heading size="lg">Realisasi per kegiatan</flux:heading>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr><th scope="col">Kegiatan</th><th scope="col">Anggaran disetujui</th><th scope="col">Realisasi</th><th scope="col">Sisa</th><th scope="col">LPJ Keuangan</th></tr></thead>
                        <tbody>
                            @foreach ($linkedExpenses as $activityId => $lines)
                                @php
                                    $activity = $activities->find($activityId);
                                    $report = $reports->get($activityId);
                                    $budget = $lines->sum('amount');
                                    $amount = $expenses[$activityId] ?? 0;
                                @endphp
                                <tr wire:key="rkag-actual-{{ $activityId }}">
                                    <td>
                                        @if ($activity)
                                            <a href="{{ route('finance.index', ['activity' => $activityId, 'gudep' => $plan->scout_group_id]) }}" class="text-emerald-700 hover:underline dark:text-emerald-400">{{ $activity->title }}</a>
                                        @else
                                            {{ $lines->first()['description'] }}
                                        @endif
                                    </td>
                                    <td>{{ $rupiah($budget) }}</td><td>{{ $rupiah($amount) }}</td><td>{{ $rupiah($budget - $amount) }}</td>
                                    <td>
                                        @if ($report)
                                            <a href="{{ route('finance.lpj', ['report' => $report->id]) }}" class="text-emerald-700 hover:underline dark:text-emerald-400">{{ $report->report_verification_id ? 'Terbit' : $states[$report->status] }}</a>
                                        @elseif ($activity)
                                            <a href="{{ route('finance.lpj', ['activity' => $activityId, 'gudep' => $plan->scout_group_id]) }}" class="text-emerald-700 hover:underline dark:text-emerald-400">Belum dibuat</a>
                                        @else
                                            Belum dibuat
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
        <section class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700" aria-label="Pengesahan RKAG">
            <flux:heading size="lg">Pengesahan</flux:heading>
            @if (($canApprove && $revision->status === 'submitted') || ($canManage && $revision->status === 'approved'))
                <flux:textarea wire:model="reason" label="{{ $revision->status === 'approved' ? 'Alasan revisi' : 'Catatan bila dikembalikan' }}" rows="2" />
            @endif
            <div class="flex flex-wrap gap-2">
                @if ($canEdit)
                    <flux:button wire:click="changeStatus('submit')" wire:confirm="Ajukan rincian RKAG yang sudah disimpan?">Ajukan RKAG</flux:button>
                @endif
                @if ($canApprove && $revision->status === 'submitted')
                    <flux:button variant="primary" wire:click="changeStatus('approve')" wire:confirm="Setujui versi RKAG ini?">Setujui</flux:button>
                    <flux:button wire:click="changeStatus('return')">Kembalikan untuk perbaikan</flux:button>
                @endif
                @if ($canManage && $revision->status === 'approved')
                    <flux:button wire:click="changeStatus('revise')">Buat revisi</flux:button>
                @endif
                @if ($canExport)
                    <flux:button data-file-preview wire:click="preview({{ $revision->version }})">Pratinjau PDF</flux:button>
                    <flux:button data-file-preview wire:click="exportExcel({{ $revision->version }})">Ekspor Excel</flux:button>
                @endif
            </div>
        </section>
        <section class="space-y-3" aria-label="Riwayat dan dokumen RKAG">
            <flux:heading size="lg">Riwayat dan dokumen</flux:heading>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr><th scope="col">Versi</th><th scope="col">Status</th><th scope="col">Anggaran</th><th scope="col">Alasan revisi</th><th scope="col">Pengesahan</th><th scope="col">Dokumen</th></tr></thead>
                    <tbody>
                        @foreach ($revisions as $history)
                            <tr wire:key="version-{{ $history->id }}">
                                <td>{{ $history->version }}</td><td>{{ $states[$history->status] }}</td><td>{{ $rupiah($history->planned_expense) }}</td><td>{{ $history->reason ?? '—' }}</td>
                                <td>{{ $history->approver?->name ?? '—' }}{{ $history->approved_at ? ' · '.$history->approved_at->format('d/m/Y H:i') : '' }}</td>
                                <td class="flex flex-wrap gap-2">
                                    @if ($history->officialDocument)
                                        <flux:button size="sm" :href="route('reports.published-documents.show', ['code' => $history->officialDocument->code])">Buka arsip</flux:button>
                                    @elseif ($canExport && $history->status === 'approved')
                                        <flux:button size="sm" wire:click="publish({{ $history->version }})" wire:confirm="Terbitkan dokumen resmi untuk versi ini?">Terbitkan</flux:button>
                                    @endif
                                    @if ($canExport && $history->id !== $revision->id)
                                        <flux:button size="sm" data-file-preview wire:click="preview({{ $history->version }})">Pratinjau PDF</flux:button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
