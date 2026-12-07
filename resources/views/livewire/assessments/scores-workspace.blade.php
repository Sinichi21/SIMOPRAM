<div class="min-w-0 space-y-4" x-data>
    @include('livewire.assessments.attendance-calculation')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">Input Nilai Siswa</flux:heading>
        <flux:button :href="route('assessments.scores')" wire:navigate>Tabel Klasik</flux:button>
    </div>

    @if (session('success'))
        <flux:text>{{ session('success') }}</flux:text>
    @endif

    <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
        <flux:select label="Konfigurasi Penilaian"
            x-on:change="{{ $selectedConfig ? "\$dispatch('workspace-config', \$event.target)" : "\$wire.\$set('configId', Number(\$event.target.value) || null)" }}">
            <option value="">Pilih konfigurasi</option>
            @foreach ($configs as $config)
                <option value="{{ $config->id }}" @selected($config->id === $configId)>
                    {{ $config->name }} · {{ $config->academicYear?->name }} · {{ $config->semester?->name }}
                </option>
            @endforeach
        </flux:select>
    </div>

    @if ($selectedConfig)
        <flux:modal wire:model="showDescriptionEditor">
            <form wire:submit="saveDescription">
                <flux:heading>Edit Deskripsi Siswa</flux:heading>
                <flux:text>Saran sesuai predikat: {{ $suggestedDescription ?: 'Belum tersedia.' }}</flux:text>
                <flux:textarea wire:model="descriptionText" label="Deskripsi siswa" rows="5" />
                <flux:error name="semester" />
                <flux:button type="submit" variant="primary">Simpan Deskripsi Khusus</flux:button>
                <flux:button type="button" wire:click="saveDescription(true)">Gunakan Saran Predikat</flux:button>
            </form>
        </flux:modal>
        @php
            $columns = [
                ['key' => 'name', 'label' => 'Siswa', 'width' => 224],
                ['key' => 'nis', 'label' => 'NIS', 'width' => 112],
                ['key' => 'classroom', 'label' => 'Kelas', 'width' => 108],
            ];
            foreach ($workspaceFactors as $factor) {
                $columns[] = [
                    'key' => (int) $factor['assessment_factor_id'],
                    'label' => ($factor['name'] ?? 'Faktor '.$factor['assessment_factor_id']).' · '.number_format($factor['weight'] ?? 0, 2).'%',
                    'width' => 164,
                    'weight' => (float) ($factor['weight'] ?? 0),
                ];
            }
            array_push($columns,
                ['key' => 'result', 'label' => 'Nilai Akhir', 'width' => 108],
                ['key' => 'grade', 'label' => 'Predikat', 'width' => 94],
                ['key' => 'description', 'label' => 'Deskripsi', 'width' => 256],
                ['key' => 'complete', 'label' => 'Kelengkapan', 'width' => 136],
            );
        @endphp
        <div wire:key="workspace-{{ $selectedConfig->id }}" x-data="dataWorkspace({
            columns: @js($columns),
            blockSize: {{ $blockSize }},
            scope: @js(\App\Support\AutosaveChanges::scope('semester', $selectedConfig->id)),
            readOnly: @js($semesterLocked || !auth()->user()->can('assessments.scores.manage')),
            load: (...args) => $wire.workspaceRows(...args),
            save: (...args) => $wire.workspaceSave(...args),
            analyze: (...args) => $wire.workspaceAnalysis(...args),
            intercept: (method, callback) => $wire.$interceptMessage(method, callback),
        })" x-id="['workspace']" x-bind:id="$id('workspace')"
            x-on:workspace-config.window="changeConfig($event.detail, $wire)"
            x-on:workspace-description-saved.window="reload(false)"
            class="min-w-0 space-y-3">
            @if ($snapshot)
                <flux:text>Snapshot resmi v{{ $snapshot->version }} · {{ $snapshot->locked_at?->timezone('Asia/Makassar')->format('d M Y H:i') }} WITA</flux:text>
            @elseif ($semesterLocked)
                <flux:text>Semester terkunci. Buka Laporan Nilai untuk melihat snapshot resmi dari konfigurasi yang dikunci.</flux:text>
            @endif
            <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                <flux:input label="Cari Siswa" placeholder="Nama atau NIS" maxlength="100" type="search"
                    x-model="search" x-on:input="changeSearch($event.target.value)" />
                <flux:select label="Kelas" x-on:change="setFilter('classroom', $event.target.value, $event.target)">
                    <option value="">Semua Kelas</option>
                    @foreach ($classrooms as $classroom)
                        <option value="{{ $classroom->id }}">{{ $classroom->name }}</option>
                    @endforeach
                </flux:select>
                @unless ($snapshot)
                    <flux:select label="Golongan" x-on:change="setFilter('level', $event.target.value, $event.target)">
                        <option value="">Semua Golongan</option>
                        @foreach ($scoutLevels as $scoutLevel)
                            <option value="{{ $scoutLevel->id }}">{{ $scoutLevel->name }}</option>
                        @endforeach
                    </flux:select>
                @endunless
                <flux:select label="Urutkan" x-on:change="setFilter('sort', $event.target.value, $event.target)">
                    <option value="name">Nama</option>
                    <option value="nis">NIS</option>
                </flux:select>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <flux:button size="sm" x-show="attendanceStudentId()" x-on:click="transition(() => $wire.explainAttendance(attendanceStudentId()))">
                    Detail Perhitungan Kehadiran
                </flux:button>
                <flux:button size="sm" x-on:click="copySelection()" x-bind:disabled="!active || sheet === 'sync' || sheet === 'analysis'">Salin</flux:button>
                @can('assessments.scores.manage')
                    @unless ($semesterLocked)
                        <flux:button size="sm" x-on:click="pasteSelection()" x-bind:disabled="!active || sheet !== 'input'">Tempel</flux:button>
                        <flux:button size="sm" x-on:click="history(false)" x-bind:disabled="sheet !== 'input'">Urungkan</flux:button>
                        <flux:button size="sm" x-on:click="history(true)" x-bind:disabled="sheet !== 'input'">Ulangi</flux:button>
                        <flux:button size="sm" x-on:click="fill()" x-bind:disabled="sheet !== 'input'">Isi ke Bawah</flux:button>
                        <flux:button size="sm" x-show="selectedStudent" x-on:click="transition(() => $wire.editDescription(selectedStudent))">
                            Edit Deskripsi
                        </flux:button>
                    @endunless
                @endcan
                @can('assessments.calculate')
                    @unless ($semesterLocked)
                        <flux:button size="sm" x-on:click="transition(async () => { await $wire.refreshAttendanceScores(); await reload(false) })">
                            Perbarui Kehadiran
                        </flux:button>
                        <flux:button size="sm" x-on:click="if (confirm('Hitung nilai akhir seluruh siswa?')) transition(async () => { await $wire.calculateAll(); await reload(false) })">
                            Hitung Semua Nilai
                        </flux:button>
                    @endunless
                @endcan
                @can('reports.grades.view')
                    <flux:button size="sm" :href="route('reports.grades')" wire:navigate>Laporan dan Ekspor</flux:button>
                @endcan
                <details class="relative">
                    <summary class="cursor-pointer px-2 py-1 text-sm">Lebar Kolom</summary>
                    <div class="absolute left-0 z-10 mt-1 max-h-64 w-64 max-w-[75vw] space-y-2 overflow-auto rounded-lg border border-zinc-200 bg-white p-3 shadow-lg dark:border-zinc-700 dark:bg-zinc-900">
                        <flux:button size="sm" x-on:click="resetColumns()">Reset Lebar</flux:button>
                        <template x-for="(column, index) in columns" x-bind:key="column.key">
                            <label class="flex items-center justify-between gap-2 text-sm">
                                <span x-text="column.label"></span>
                                <input type="number" min="80" max="420" step="1" class="w-20 rounded border border-zinc-300 px-2 py-1 dark:border-zinc-600"
                                    x-bind:value="column.width" x-on:change="resizeColumn(index, $event.target.valueAsNumber)">
                            </label>
                        </template>
                    </div>
                </details>
            </div>

            <div wire:ignore x-show="sheet === 'input' || sheet === 'recap'"
                x-ref="viewport" tabindex="0" role="grid" aria-label="Nilai semester"
                x-on:scroll.passive="draw()" x-on:click="select($event)" x-on:keydown="key($event)"
                x-on:copy="copy($event)" x-on:paste="paste($event)"
                class="data-workspace-viewport h-[min(60vh,580px)] overflow-auto rounded-lg border border-zinc-200 bg-white text-sm focus-visible:outline-2 dark:border-zinc-700 dark:bg-zinc-900">
                <div x-ref="surface" class="relative min-w-full">
                    <div x-ref="header" role="row" aria-rowindex="1" class="data-workspace-header"></div>
                    <div x-ref="body" role="rowgroup" class="relative"></div>
                </div>
            </div>

            <div x-cloak x-show="sheet === 'analysis'" class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading>Distribusi Predikat</flux:heading>
                <flux:text x-show="!analysis && !analysisFailed">Memuat analisis…</flux:text>
                <flux:button x-show="analysisFailed" size="sm" x-on:click="loadAnalysis()">Coba Muat Analisis Lagi</flux:button>
                <template x-if="analysis">
                    <div class="space-y-2">
                        <p class="text-sm" x-text="analysis.complete + ' dari ' + analysis.total + ' siswa dinilai · ' + analysis.incomplete + ' belum lengkap'"></p>
                        <template x-for="entry in analysis.distribution" x-bind:key="entry.label">
                            <div class="grid grid-cols-[5rem_1fr_3rem] items-center gap-2 text-sm">
                                <span x-text="entry.label ?? 'Tanpa predikat'"></span>
                                <meter class="w-full" min="0" x-bind:max="analysis.complete" x-bind:value="entry.count"
                                    x-bind:aria-label="entry.label ?? 'Tanpa predikat'"></meter>
                                <span x-text="entry.count"></span>
                            </div>
                        </template>
                    </div>
                </template>
            </div>

            <div x-cloak x-show="sheet === 'sync'" class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading>Sinkronisasi</flux:heading>
                <flux:text x-text="status"></flux:text>
                <flux:button size="sm" x-show="dirty && !readOnly" x-bind:disabled="saving" x-on:click="flush()">Coba Simpan</flux:button>
                <flux:button size="sm" x-show="dirty" x-bind:disabled="saving" x-on:click="discard()">Buang Perubahan Tertunda</flux:button>
                <template x-for="(failure, id) in failures" x-bind:key="id">
                    <div class="space-y-2 border-t border-zinc-200 pt-2 dark:border-zinc-700">
                        <p class="text-sm" x-text="failure.error ?? 'Konflik nilai siswa #' + id"></p>
                        <template x-for="(server, field) in (failure.conflicts ?? {})" x-bind:key="field">
                            <p class="text-sm" x-text="(columns.find(column => String(column.key) === field)?.label ?? field) + ' · Server: ' + (server ?? 'kosong') + ' · Lokal: ' + (pending[id]?.[field]?.value ?? 'kosong')"></p>
                        </template>
                        <flux:button size="sm" x-show="failure.conflicts" x-bind:disabled="saving" x-on:click="resolve(id, true)">Simpan Nilai Lokal</flux:button>
                        <flux:button size="sm" x-bind:disabled="saving" x-on:click="resolve(id, false)">Buang Perubahan Baris</flux:button>
                    </div>
                </template>
            </div>

            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-zinc-600 dark:text-zinc-300">
                <span x-text="range"></span>
                <span role="status" x-text="status"></span>
                <span x-show="pendingCount" x-text="pendingCount + ' tertunda'"></span>
                <span x-show="failureCount" x-text="failureCount + ' baris perlu ditinjau'"></span>
                <span x-show="lastSaved" x-text="lastSaved ? 'Tersimpan ' + new Date(lastSaved).toLocaleTimeString('id-ID') : ''"></span>
                <span x-show="active" x-text="active ? (bounds().bottom - bounds().top + 1) * (bounds().right - bounds().left + 1) + ' sel dipilih' : ''"></span>
                <span role="status" x-text="notice"></span>
                <flux:button size="sm" x-show="loadFailed" x-on:click="reload(false)">Coba Muat Lagi</flux:button>
            </div>

            <nav aria-label="Sheet penilaian semester" class="flex flex-wrap gap-2 border-t border-zinc-200 pt-2 dark:border-zinc-700">
                @foreach (['input' => 'Input Nilai', 'recap' => 'Rekap Nilai', 'analysis' => 'Analisis', 'sync' => 'Sinkronisasi'] as $key => $label)
                    <flux:button size="sm" x-bind:aria-pressed="sheet === @js($key)" x-on:click="setSheet(@js($key))">{{ $label }}</flux:button>
                @endforeach
            </nav>
        </div>
    @else
        <flux:text>Pilih konfigurasi penilaian untuk membuka workspace.</flux:text>
    @endif
</div>
