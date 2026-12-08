<div class="space-y-6">

    <div
        class="flex flex-col gap-4
               lg:flex-row
               lg:items-end
               lg:justify-between"
    >
        <div>
            <h1 class="text-2xl font-semibold">
                Rekap Nilai
            </h1>

            <p class="mt-1 text-sm text-zinc-500">
                Rekap hasil penilaian Pramuka
                berdasarkan periode dan kelas.
            </p>
        </div>

        @can('reports.grades.view')
            <flux:button wire:click="$set('showMonitoring', true)">Monitoring Penilaian</flux:button>
            <flux:modal wire:model="showMonitoring" class="md:w-4xl">
                <div class="space-y-4">
                    <flux:heading size="lg">Monitoring Kelengkapan Penilaian</flux:heading>
                    @if ($showMonitoring)
                        @if ($monitor)
                            <flux:text>{{ $monitor['summary']['total'] }} anggota, {{ $monitor['summary']['empty'] }} belum diisi,
                                {{ $monitor['summary']['inProgress'] }} dalam proses, {{ $monitor['summary']['complete'] }} lengkap,
                                {{ $monitor['summary']['finalized'] }} final, {{ $monitor['summary']['published'] }} dipublikasikan,
                                progres {{ $monitor['summary']['percent'] }}%.</flux:text>
                            <flux:select label="Kelompokkan berdasarkan" wire:model.live="monitorGroup">
                                <option value="classroom">Rombongan belajar</option>
                                <option value="level">Golongan</option>
                                <option value="grade">Tingkatan kelas</option>
                                <option value="unit">Barung atau regu</option>
                            </flux:select>
                            <flux:select label="Urutkan cakupan" wire:model.live="monitorSort">
                                <option value="name">Nama cakupan</option>
                                <option value="progress">Progres tertinggi</option>
                                <option value="total">Anggota terbanyak</option>
                            </flux:select>
                            <div class="overflow-x-auto">
                                <table class="w-full text-left text-sm">
                                    <thead><tr><th>Cakupan</th><th>Total</th><th>Belum diisi</th><th>Dalam proses</th><th>Lengkap</th><th>Final</th><th>Progres</th><th>Aksi</th></tr></thead>
                                    <tbody>
                                        @forelse ($monitor['rows'] as $id => $row)
                                            <tr wire:key="monitor-{{ $monitorGroup }}-{{ $id }}">
                                                <td>{{ $row['name'] }}</td><td>{{ $row['total'] }}</td><td>{{ $row['empty'] }}</td>
                                                <td>{{ $row['inProgress'] }}</td><td>{{ $row['complete'] }}</td><td>{{ $row['finalized'] }}</td><td>{{ $row['percent'] }}%</td>
                                                <td><flux:button size="sm" wire:click="$set('monitorDetail', {{ $id }})">Detail</flux:button></td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="8">Tidak ada anggota pada periode ini.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                            @if ($monitorDetail !== null && $monitor['rows']->has($monitorDetail))
                                <flux:heading>{{ $monitor['rows'][$monitorDetail]['name'] }}</flux:heading>
                                <flux:input label="Cari nama anggota" wire:model.live.debounce.300ms="monitorSearch" />
                                <flux:select label="Status nilai" wire:model.live="monitorStatus">
                                    <option value="all">Semua status</option>
                                    <option value="empty">Belum diisi</option>
                                    <option value="in-progress">Dalam proses</option>
                                    <option value="complete">Lengkap</option>
                                    <option value="finalized">Difinalisasi</option>
                                    <option value="published">Dipublikasikan</option>
                                </flux:select>
                                <div class="overflow-x-auto">
                                    <table class="w-full text-left text-sm">
                                        <thead><tr><th>Anggota</th><th>Kelas</th><th>Golongan</th><th>Komponen terisi</th><th>Komponen kosong</th><th>Status</th><th>Terakhir diperbarui</th></tr></thead>
                                        <tbody>
                                            @forelse ($monitor['details'] as $member)
                                                <tr wire:key="monitor-member-{{ $member['id'] }}">
                                                    <td>{{ $member['name'] }}</td><td>{{ $member['classroom'] ?? '—' }}</td><td>{{ $member['level'] ?? '—' }}</td>
                                                    <td>{{ $member['filled'] ?: '—' }}</td><td>{{ $member['missing'] ?: '—' }}</td>
                                                    <td>{{ $member['published'] ? 'Dipublikasikan' : ($member['finalized'] ? 'Final' : ($member['complete'] ? 'Lengkap' : ($member['started'] ? 'Dalam proses' : 'Belum diisi'))) }}</td>
                                                    <td>{{ $member['updated'] ?? '—' }} @if ($member['editor'])<br>{{ $member['editor'] }}@endif</td>
                                                </tr>
                                            @empty
                                                <tr><td colspan="7">Anggota tidak ditemukan.</td></tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                                {{ $monitor['details']->links() }}
                                @can('assessments.scores.view')
                                    <flux:button :href="route('assessments.scores')">Buka Penginputan Nilai</flux:button>
                                @endcan
                            @endif
                        @else
                            <flux:text>Konfigurasi penilaian aktif tidak ditemukan.</flux:text>
                        @endif
                    @endif
                </div>
            </flux:modal>
        @endcan

        @can('reports.export')
            <flux:button wire:click="$set('showScopedExport', true)" :disabled="$isOfficialSnapshot">Ekspor Hasil Penilaian</flux:button>
            <flux:modal wire:model="showScopedExport" class="md:w-lg">
                <div class="space-y-4">
                    <flux:heading size="lg">Ekspor Hasil Penilaian</flux:heading>
                    @if ($showScopedExport)
                        <flux:select label="Cakupan" wire:model.live="exportScopeType">
                            <option value="all">Seluruh anggota</option>
                            <option value="level">Golongan</option>
                            <option value="grade">Tingkatan kelas</option>
                            <option value="classroom">Rombongan belajar</option>
                            <option value="unit">Barung atau regu</option>
                            <option value="student">Anggota tertentu</option>
                        </flux:select>
                        @if ($exportScopeType !== 'all')
                            @if ($exportScopeType === 'student')
                                <flux:input label="Cari nama anggota" wire:model.live.debounce.300ms="exportSearch" />
                            @endif
                            <div wire:key="export-selection-{{ $exportScopeType }}" class="max-h-48 space-y-2 overflow-y-auto">
                                @foreach ($this->scopedOptions as $id => $label)
                                    <flux:checkbox wire:key="export-option-{{ $exportScopeType }}-{{ $id }}"
                                        wire:model.live="exportSelection" value="{{ $id }}" :label="$label" />
                                @endforeach
                            </div>
                        @endif
                        <flux:text>{{ $summary['complete'] }} dari {{ $summary['total'] }} anggota memiliki nilai lengkap.</flux:text>
                        <flux:text>{{ $summary['finalized'] ?? 0 }} anggota difinalisasi.</flux:text>
                        @if ($summary['total'])
                            <progress class="w-full" aria-label="Kelengkapan nilai" value="{{ $summary['complete'] }}" max="{{ $summary['total'] }}"></progress>
                        @else
                            <flux:text>Tidak ada anggota dalam cakupan terpilih.</flux:text>
                        @endif
                        <flux:select label="Jenis ekspor" wire:model.live="exportMode">
                            <option value="draft">Sementara (data berjalan)</option>
                            <option value="final">Final</option>
                        </flux:select>
                        @if ($exportMode === 'final' && $summary['complete'] < $summary['total'])
                            <flux:text>Lengkapi nilai wajib semua anggota terpilih untuk mengekspor hasil final.</flux:text>
                        @elseif ($exportMode === 'final' && ! ($summary['attendanceCurrent'] ?? true))
                            <flux:text>Sinkronkan nilai kehadiran anggota terpilih sebelum mengekspor hasil final.</flux:text>
                        @endif
                        <flux:error name="export" />
                        <flux:error name="scores" />
                        <flux:error name="semester" />
                        <flux:error name="reopenReason" />
                        @if (session('grade-export-status'))
                            <flux:text role="status">{{ session('grade-export-status') }}</flux:text>
                        @endif
                        @canany(['assessments.finalize', 'semester_closures.manage'])
                            @if ($summary['total'] > 0)
                                <div class="space-y-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                                    <flux:button wire:click="changeMemberFinalization" wire:loading.attr="disabled"
                                        :disabled="($summary['finalized'] ?? 0) === $summary['total']"
                                        wire:confirm="Finalisasi dan kunci nilai anggota dalam cakupan ini?">Finalisasi Nilai</flux:button>
                                    @if ($summary['finalized'] ?? 0)
                                        @can('semester_closures.manage')
                                            <flux:textarea label="Alasan pembukaan kembali" wire:model="reopenReason" />
                                            <flux:button wire:click="changeMemberFinalization(true)" wire:loading.attr="disabled"
                                                wire:confirm="Buka kembali nilai final dalam cakupan ini?">Buka Kembali Nilai</flux:button>
                                        @endcan
                                    @endif
                                </div>
                            @endif
                        @endcanany
                        <div class="flex flex-wrap justify-end gap-2">
                            <flux:modal.close><flux:button>Batal</flux:button></flux:modal.close>
                            <flux:button wire:click="exportExcel(true)" wire:loading.attr="disabled" data-file-preview :disabled="! $canExport">Ekspor Excel</flux:button>
                            <form action="{{ route('reports.grades.pdf') }}" method="post" target="_blank" rel="noopener noreferrer">
                                @csrf
                                <input type="hidden" name="academic_year_id" value="{{ $academicYearId }}">
                                <input type="hidden" name="semester_id" value="{{ $semesterId }}">
                                <input type="hidden" name="mode" value="{{ $exportMode }}">
                                <input type="hidden" name="scope" value="{{ $exportScopeType }}">
                                <input type="hidden" name="review" value="1">
                                <label class="flex items-center gap-2">
                                    <input type="checkbox" name="hide_signatures" value="1">
                                    Sembunyikan tanda tangan pada pratinjau
                                </label>
                                @foreach ($exportSelection as $id)
                                    <input wire:key="export-pdf-selection-{{ $id }}" type="hidden" name="selection[]" value="{{ $id }}">
                                @endforeach
                                <flux:button type="submit" variant="primary" :disabled="! $canExport" wire:loading.attr="disabled">Pratinjau PDF</flux:button>
                                @if ($exportMode === 'final' && $canExport && ($summary['finalized'] ?? 0) === $summary['total'])
                                    <flux:button type="submit" name="issue" value="1"
                                        x-on:click="if (!confirm('Terbitkan dan arsipkan PDF final ini?')) $event.preventDefault()">Terbitkan PDF Resmi</flux:button>
                                @endif
                            </form>
                        </div>
                    @endif
                </div>
            </flux:modal>
            @php
                $exportScope = $selectedConfig && ! $isOfficialSnapshot
                    ? json_encode([\App\Support\AutosaveChanges::scope('semester', $selectedConfig->id)]) : null;
            @endphp

            <div
                class="flex flex-wrap gap-2"
            >

                <button
                    type="button"
                    data-file-preview data-autosave-confirm="{{ $exportScope }}" wire:click="exportCsv"
                    wire:loading.attr="disabled"
                    wire:target="exportCsv"
                    class="rounded-lg border
                        border-zinc-300
                        px-4 py-2
                        text-sm font-medium
                        hover:bg-zinc-50
                        disabled:opacity-50
                        dark:border-zinc-700
                        dark:hover:bg-zinc-800"
                >
                    <span
                        wire:loading.remove
                        wire:target="exportCsv"
                    >
                        Export CSV
                    </span>

                    <span
                        wire:loading
                        wire:target="exportCsv"
                    >
                        Memproses...
                    </span>
                </button>


                <button
                    type="button"
                    data-file-preview data-autosave-confirm="{{ $exportScope }}" wire:click="exportExcel"
                    wire:loading.attr="disabled"
                    wire:target="exportExcel"
                    class="rounded-lg border
                        border-zinc-300
                        px-4 py-2
                        text-sm font-medium
                        hover:bg-zinc-50
                        disabled:opacity-50
                        dark:border-zinc-700
                        dark:hover:bg-zinc-800"
                >
                    <span
                        wire:loading.remove
                        wire:target="exportExcel"
                    >
                        Export Excel
                    </span>

                    <span
                        wire:loading
                        wire:target="exportExcel"
                    >
                        Memproses...
                    </span>
                </button>

                <form action="{{ route('reports.grades.pdf') }}" method="get" target="_blank" rel="noopener noreferrer"
                    class="flex flex-wrap items-center gap-2">
                    @foreach (array_filter(['academic_year_id' => $academicYearId, 'semester_id' => $semesterId,
                        'classroom_id' => $classroomId, 'closure' => $closureId, 'search' => $search, 'review' => 1],
                        fn ($value) => $value !== null && $value !== '') as $name => $value)
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endforeach
                    <flux:button type="submit" variant="primary" data-autosave-confirm="{{ $exportScope }}">Export PDF</flux:button>
                    <details wire:key="grade-pdf-options" class="relative">
                        <summary class="cursor-pointer rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700">Opsi PDF</summary>
                        <div class="absolute right-0 z-10 mt-2 w-64 max-w-[85vw] space-y-3 rounded-lg border border-zinc-300 bg-white p-4 text-sm shadow-lg dark:border-zinc-700 dark:bg-zinc-900">
                            <label class="block">
                                Ukuran kertas
                                <select name="paper" class="mt-1 w-full rounded-lg border border-zinc-300 p-2 dark:border-zinc-700">
                                    <option value="a4">A4 landscape</option>
                                    <option value="a3">A3 landscape</option>
                                </select>
                            </label>
                            @foreach (['nis' => 'NIS', 'classroom' => 'kelas', 'description' => 'deskripsi',
                                'weights' => 'bobot komponen', 'signatures' => 'blok penandatangan pada pratinjau'] as $option => $label)
                                <label class="flex items-center gap-2">
                                    <input type="checkbox" name="hide_{{ $option }}" value="1">
                                    Sembunyikan {{ $label }}
                                </label>
                            @endforeach
                            <flux:button type="submit" name="issue" value="1" size="sm" data-autosave-confirm="{{ $exportScope }}"
                                x-on:click="if (!confirm('Terbitkan dan arsipkan PDF ini sebagai dokumen resmi?')) $event.preventDefault()">
                                Terbitkan PDF resmi
                            </flux:button>
                        </div>
                    </details>
                </form>

            </div>

        @endcan
        @can('assessment_audit.view')
            <flux:button :href="route('assessment-audit.index')">Riwayat Penilaian</flux:button>
        @endcan


        @error('export')

            <div data-file-preview-error
                class="mt-2 text-sm
                    text-red-600"
            >
                {{ $message }}
            </div>

        @enderror
    </div>


    <div
        class="grid gap-4 rounded-xl
               border border-zinc-200
               bg-white p-5
               md:grid-cols-4
               dark:border-zinc-800
               dark:bg-zinc-900"
    >

        <div>
            <label class="mb-1 block text-sm font-medium">
                Tahun Ajaran
            </label>

            <select
                wire:model.live="academicYearId"
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >
                <option value="">
                    -- Pilih --
                </option>

                @foreach ($academicYears as $year)
                    <option value="{{ $year->id }}">
                        {{ $year->name }}
                    </option>
                @endforeach
            </select>
        </div>


        <div>
            <label class="mb-1 block text-sm font-medium">
                Semester
            </label>

            <select
                wire:model.live="semesterId"
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >
                <option value="">
                    -- Pilih --
                </option>

                @foreach ($semesters as $semester)
                    <option value="{{ $semester->id }}">
                        {{ $semester->name }}
                    </option>
                @endforeach
            </select>
        </div>


        <div>
            <label class="mb-1 block text-sm font-medium">
                Kelas
            </label>

            <select
                wire:model.live="classroomId"
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >
                <option value="">
                    Semua Kelas
                </option>

                @foreach ($classrooms as $classroom)
                    <option value="{{ $classroom->id }}">
                        {{ $classroom->name }}
                    </option>
                @endforeach
            </select>
        </div>

        <div>
            <label
                class="mb-1 block text-sm font-medium"
            >
                Sumber Laporan
            </label>

            <select
                wire:model.live="closureId"
                class="w-full rounded-lg
                    border border-zinc-300
                    bg-white px-3 py-2
                    text-sm
                    dark:border-zinc-700
                    dark:bg-zinc-950"
            >

                <option value="">
                    Data Berjalan
                </option>


                @foreach (
                    $closures
                    as $closure
                )

                    <option
                        value="{{ $closure->id }}"
                    >
                        Versi {{ $closure->version }}
                        —
                        {{ $closure
                            ->locked_at
                            ?->format(
                                'd/m/Y H:i'
                            ) }}

                        @if ($closure->isLocked())
                            — Terkunci
                        @else
                            — Dibuka Kembali
                        @endif
                    </option>

                @endforeach

            </select>
        </div>

        <div>
            <label class="mb-1 block text-sm font-medium">
                Cari Siswa
            </label>

            <input
                wire:model.live.debounce.300ms="search"
                type="search"
                placeholder="Nama / NIS..."
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >
        </div>

    </div>


    @if (! $selectedConfig)

        <div
            class="rounded-xl border
                   border-amber-200
                   bg-amber-50 p-6
                   text-sm text-amber-700
                   dark:border-amber-900
                   dark:bg-amber-950
                   dark:text-amber-300"
        >
            Belum ada konfigurasi penilaian aktif
            untuk tahun ajaran dan semester ini.
        </div>

    @else

        <div>
            <div class="font-semibold">
                {{ $selectedConfig->name }}
            </div>

            <div class="text-sm text-zinc-500">
                {{ $selectedConfig->academicYear?->name }}
                ·
                {{ $selectedConfig->semester?->name }}
            </div>
        </div>


        <div
            class="overflow-x-auto rounded-xl
                   border border-zinc-200
                   bg-white
                   dark:border-zinc-800
                   dark:bg-zinc-900"
        >

            @if (
                $syncStatus
                &&
                (
                    $syncStatus['attendance']['is_stale']
                    ||
                    $syncStatus['final']['is_stale']
                )
            )

                <div
                    class="rounded-xl border
                        border-amber-300
                        bg-amber-50
                        px-4 py-3
                        text-sm
                        text-amber-800
                        dark:border-amber-900
                        dark:bg-amber-950/40
                        dark:text-amber-300"
                >

                    <div class="font-semibold">
                        Data nilai belum sinkron

                        @can('assessment_sync.view')

                            <div class="mt-3">

                                <a
                                    href="{{ route(
                                        'assessment-sync.index'
                                    ) }}"
                                    wire:navigate
                                    class="inline-flex
                                        rounded-lg
                                        bg-amber-700
                                        px-4 py-2
                                        text-xs font-medium
                                        text-white
                                        hover:bg-amber-800"
                                >
                                    Buka Sinkronisasi Penilaian
                                </a>

                            </div>

                        @endcan
                    </div>

                    <p class="mt-1">
                        Sebagian nilai belum menggunakan
                        konfigurasi penilaian terbaru.
                        Lakukan sinkronisasi sebelum
                        mencetak atau mengekspor laporan.
                    </p>


                    <div
                        class="mt-3 flex flex-wrap gap-4
                            text-xs"
                    >

                        <span>
                            Nilai Kehadiran:
                            <strong>
                                {{ number_format(
                                    $syncStatus[
                                        'attendance'
                                    ][
                                        'stale_count'
                                    ]
                                ) }}
                            </strong>
                            belum sinkron
                        </span>


                        <span>
                            Nilai Akhir:
                            <strong>
                                {{ number_format(
                                    $syncStatus[
                                        'final'
                                    ][
                                        'stale_count'
                                    ]
                                ) }}
                            </strong>
                            belum sinkron
                        </span>

                        @if (
                            (
                                $syncStatus[
                                    'final'
                                ][
                                    'configuration_changed_count'
                                ]
                                ?? 0
                            ) > 0
                        )

                            <span>
                                Konfigurasi berubah:
                                <strong>
                                    {{ number_format(
                                        $syncStatus[
                                            'final'
                                        ][
                                            'configuration_changed_count'
                                        ]
                                    ) }}
                                </strong>
                                siswa
                            </span>

                        @endif

                    </div>

                </div>

            @endif


            @error('export')

                <div
                    class="rounded-lg border
                        border-red-200
                        bg-red-50
                        px-4 py-3
                        text-sm
                        text-red-700
                        dark:border-red-900
                        dark:bg-red-950/40
                        dark:text-red-300"
                >
                    {{ $message }}
                </div>

            @enderror

            @if (
                $reportSource
                === 'snapshot'
                &&
                $selectedClosure
            )

                <div
                    class="rounded-xl border
                        border-green-200
                        bg-green-50
                        px-4 py-4
                        text-sm
                        text-green-800
                        dark:border-green-900
                        dark:bg-green-950/40
                        dark:text-green-300"
                >

                    <div
                        class="flex flex-col gap-3
                            lg:flex-row
                            lg:items-center
                            lg:justify-between"
                    >

                        <div>

                            <div class="font-semibold">
                                Snapshot Nilai Resmi
                            </div>

                            <p class="mt-1">
                                Laporan menggunakan snapshot
                                semester versi
                                <strong>
                                    {{ $selectedClosure->version }}
                                </strong>
                                yang dibuat pada
                                {{ $selectedClosure
                                    ->locked_at
                                    ?->format(
                                        'd/m/Y H:i'
                                    ) }}.
                            </p>

                        </div>


                        <div
                            class="rounded-lg
                                bg-white/70
                                px-3 py-2
                                font-mono
                                text-xs
                                dark:bg-zinc-900/60"
                            title="{{ $selectedClosure->snapshot_checksum }}"
                        >
                            Checksum:
                            {{
                                $selectedClosure
                                    ->snapshot_checksum
                                    ? substr(
                                        $selectedClosure
                                            ->snapshot_checksum,
                                        0,
                                        16
                                    )
                                        . '...'
                                    : '-'
                            }}
                        </div>

                    </div>

                </div>

            @else

                <div
                    class="rounded-xl border
                        border-blue-200
                        bg-blue-50
                        px-4 py-3
                        text-sm
                        text-blue-700
                        dark:border-blue-900
                        dark:bg-blue-950/40
                        dark:text-blue-300"
                >
                    <strong>
                        Data Berjalan
                    </strong>

                    <span class="ml-1">
                        Laporan menggunakan nilai terkini
                        dari StudentScore dan FinalGrade.
                    </span>
                </div>

            @endif

            <table class="w-full text-left text-sm">

                <thead>
                    <tr
                        class="border-b
                               border-zinc-200
                               text-zinc-500
                               dark:border-zinc-800"
                    >
                        <th class="whitespace-nowrap p-3">
                            NIS
                        </th>

                        <th class="min-w-48 p-3">
                            Nama
                        </th>

                        <th class="p-3">
                            Kelas
                        </th>


                        @foreach (
                            $selectedConfig->items
                            as $item
                        )
                            <th class="min-w-32 p-3">
                                {{ $item->factor?->name ?? 'Faktor '.$item->assessment_factor_id }}

                                <div class="text-xs font-normal">
                                    {{ number_format(
                                        $item->weight,
                                        2
                                    ) }}%
                                </div>
                            </th>
                        @endforeach


                        <th class="p-3">
                            Akhir
                        </th>

                        <th class="p-3">
                            Predikat
                        </th>

                        <th class="min-w-40 p-3">
                            Deskripsi
                        </th>
                    </tr>
                </thead>


                <tbody>

                    @forelse ($students as $student)

                        @php
                            $studentScores =
                                $scores->get(
                                    $student->id,
                                    collect()
                                );

                            $final =
                                $finalGrades->get(
                                    $student->id
                                );

                            $enrollment =
                                $student
                                    ->enrollments
                                    ->first();
                        @endphp


                        <tr
                            wire:key="grade-report-{{ $student->id }}"
                            class="border-b
                                   border-zinc-100
                                   dark:border-zinc-800"
                        >

                            <td class="p-3">
                                {{ $student->nis }}
                            </td>

                            <td class="p-3 font-medium">
                                {{ $student->name }}
                            </td>

                            <td class="p-3">
                                {{ $enrollment
                                    ?->classroom
                                    ?->name ?? '-'
                                }}
                            </td>


                            @foreach (
                                $selectedConfig->items
                                as $item
                            )

                                @php
                                    $score =
                                        $studentScores->get(
                                            $item
                                                ->assessment_factor_id
                                        );
                                @endphp

                                <td class="p-3">
                                    {{ $score
                                        ? number_format(
                                            $score->score,
                                            2
                                        )
                                        : '-'
                                    }}
                                </td>

                            @endforeach


                            <td class="p-3 font-semibold">
                                {{ $final
                                    ? number_format(
                                        $final->final_score,
                                        2
                                    )
                                    : '-'
                                }}
                            </td>

                            <td class="p-3 font-semibold">
                                {{ $final
                                    ?->letter_grade ?? '-'
                                }}
                            </td>

                            <td class="p-3">
                                {{ $final
                                    ?->description ?? '-'
                                }}
                            </td>

                        </tr>

                    @empty

                        <tr>
                            <td
                                colspan="20"
                                class="p-8 text-center
                                       text-zinc-500"
                            >
                                Tidak ada data siswa.
                            </td>
                        </tr>

                    @endforelse

                </tbody>
            </table>

        </div>

    @endif

</div>
