<div class="min-w-0 space-y-4">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">Rekap Absensi Detail</flux:heading>
        <div class="flex flex-wrap gap-2">
            <flux:button :href="route('reports.attendance')" size="sm" wire:navigate>Rekap Ringkas</flux:button>
            @can('reports.export')
                <flux:button data-file-preview wire:click="exportExcel" wire:loading.attr="disabled" wire:target="exportExcel"
                    size="sm" variant="primary" :disabled="$filterError !== null">Ekspor Excel</flux:button>
            @endcan
        </div>
    </header>

    <section aria-label="Filter rekap" class="grid gap-3 rounded-xl border border-zinc-200 p-4 sm:grid-cols-2 xl:grid-cols-4 dark:border-zinc-700">
        <flux:select wire:model.live="academicYearId" label="Tahun ajaran">
            <option value="">Pilih tahun ajaran</option>
            @foreach ($years as $year)
                <option value="{{ $year->id }}">{{ $year->name }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="period" label="Periode">
            <option value="semester">Per semester</option>
            <option value="year">Setahun ajaran</option>
            <option value="range">Rentang tanggal</option>
        </flux:select>
        @if ($period === 'semester')
            <flux:select wire:model.live="semesterId" label="Semester">
                <option value="">Pilih semester</option>
                @foreach ($semesters as $semester)
                    <option value="{{ $semester->id }}">{{ $semester->name }}</option>
                @endforeach
            </flux:select>
        @elseif ($period === 'range')
            <flux:input wire:model.live="startDate" type="date" label="Dari tanggal" />
            <flux:input wire:model.live="endDate" type="date" label="Sampai tanggal" />
        @endif
        <flux:select wire:model.live="activityType" label="Jenis kegiatan">
            @foreach ($types as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="classroomId" label="Kelas">
            <option value="">Semua kelas</option>
            @foreach ($classrooms as $classroom)
                <option value="{{ $classroom->id }}">{{ $classroom->name }}</option>
            @endforeach
        </flux:select>
        <flux:input wire:model.live.debounce.300ms="search" type="search" label="Cari siswa" placeholder="Nama atau NIS" />
    </section>

    @if ($filterError)
        <flux:callout variant="warning">{{ $filterError }}</flux:callout>
    @else
        <section id="attendance-detail-workspace" wire:key="attendance-detail-{{ $workspaceKey }}"
            aria-label="Data Workspace absensi" class="min-w-0 overflow-hidden rounded-xl border border-zinc-200 dark:border-zinc-700"
            x-data="dataWorkspace({
                columns: @js($columns),
                blockSize: {{ $blockSize }},
                scope: 'attendance-detail',
                readOnly: true,
                load: offset => $wire.workspaceRows(offset),
                intercept: (method, callback) => $wire.$interceptMessage(method, callback),
            })">
            <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                <div>
                    <flux:heading>{{ $sessionCount }} pertemuan · {{ $types[$activityType] }}</flux:heading>
                    <flux:text size="sm">{{ $periodLabel }}</flux:text>
                </div>
                <flux:button size="sm" x-on:click="copySelection()" x-bind:disabled="!active">Salin seleksi</flux:button>
            </div>

            <div wire:ignore x-ref="viewport" tabindex="0" role="grid" aria-readonly="true" aria-label="Presensi per pertemuan"
                x-on:scroll.passive="draw()" x-on:click="select($event)" x-on:keydown="key($event)" x-on:copy="copy($event)"
                class="data-workspace-viewport h-[min(64vh,620px)] min-h-44 overflow-auto border-y border-zinc-200 text-sm focus-visible:outline-2 dark:border-zinc-700">
                <div x-ref="surface" class="relative min-w-full">
                    <div x-ref="header" role="row" aria-rowindex="1" class="data-workspace-header"></div>
                    <div x-ref="body" role="rowgroup" class="relative"></div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-3 text-sm">
                <span role="status" x-text="loadFailed ? 'Data gagal dimuat' : (range || 'Memuat data…')"></span>
                <span role="status" x-text="notice"></span>
                <flux:button size="sm" x-show="loadFailed" x-cloak x-on:click="reload(false)">Coba lagi</flux:button>
                <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-zinc-600 dark:text-zinc-300">
                    @foreach (['H' => 'Hadir', 'T' => 'Terlambat', 'S' => 'Sakit', 'I' => 'Izin', 'A' => 'Alpa', '?' => 'Belum diabsen', '-' => 'Bukan peserta'] as $code => $label)
                        <span><strong>{{ $code }}</strong> {{ $label }}</span>
                    @endforeach
                </div>
            </div>
        </section>

        <flux:text size="sm">
            @if (config('attendance.verified_scoring'))
                Rekap sementara memakai sesi terlaksana. Persentase hadir dan nilai berbobot dibagi jumlah presensi tercatat.
            @else
                Persentase hadir dibagi jumlah sesi peserta. Nilai berbobot memakai pengaturan bobot sekolah.
            @endif
        </flux:text>
    @endif
</div>
