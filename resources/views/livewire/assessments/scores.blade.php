<div class="space-y-6" x-data="autosave" x-on:input="edit($event.target)"
    x-on:focusout="if ($event.target.matches('[data-autosave-field]')) flush()"
    x-on:keydown.enter="focusNext($event)" x-on:paste="paste($event)">
    @include('livewire.assessments.attendance-calculation')
    @if ($selectedConfig && auth()->user()->can('assessments.scores.manage'))
        <div data-autosave-scope="{{ \App\Support\AutosaveChanges::scope('semester', $selectedConfig->id) }}">
            <x-autosave-status />
        </div>
    @endif
    <flux:modal wire:model="showDescriptionEditor">
        <form wire:submit="saveDescription">
            <flux:heading>Edit Deskripsi Siswa</flux:heading>
            <flux:text>Saran sesuai predikat: {{ $suggestedDescription ?: 'Belum tersedia. Atur rentang predikat lalu hitung ulang nilai.' }}</flux:text>
            <flux:textarea wire:model="descriptionText" label="Deskripsi siswa" rows="5" />
            <flux:error name="semester" />
            <flux:button type="submit" variant="primary">Simpan Deskripsi Khusus</flux:button>
            <flux:button type="button" wire:click="saveDescription(true)">Gunakan Saran Predikat</flux:button>
        </form>
    </flux:modal>

    @if (session('success'))
        <div
            class="rounded-lg border
                   border-green-200
                   bg-green-50 p-4
                   text-sm text-green-700
                   dark:border-green-900
                   dark:bg-green-950
                   dark:text-green-300"
        >
            {{ session('success') }}
        </div>
    @endif


    <div
        class="flex flex-col gap-4
               lg:flex-row
               lg:items-end
               lg:justify-between"
    >

        <div>
            <h1 class="text-2xl font-semibold">
                Input Nilai Siswa
            </h1>

            <p class="mt-1 text-sm text-zinc-500">
                Input nilai manual dan hitung nilai
                kehadiran secara otomatis.
            </p>
        </div>


        <div class="flex flex-wrap gap-2">
            <flux:button :href="route('assessments.scores', ['workspace' => 1])" wire:navigate>Data Workspace</flux:button>

            @can('assessments.calculate')

                <button
                    x-on:click="afterSave('refreshAttendanceScores')"
                    type="button"
                    class="rounded-lg border
                           border-zinc-300
                           px-4 py-2 text-sm"
                >
                    Perbarui Nilai Kehadiran
                </button>


                <button
                    x-on:click="if (confirm('Hitung nilai akhir seluruh siswa?')) afterSave('calculateAll')"
                    type="button"
                    class="rounded-lg bg-zinc-900
                           px-4 py-2 text-sm
                           font-medium text-white
                           dark:bg-white
                           dark:text-zinc-900"
                >
                    Hitung Semua Nilai
                </button>

            @endcan

        </div>

    </div>


    <div
        class="grid gap-4
               md:grid-cols-3"
    >

        <div>

            <label class="mb-1 block text-sm font-medium">
                Konfigurasi Penilaian
            </label>

            <select
                x-on:change="changeConfig($event.target)"
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >

                <option value="">
                    -- Pilih Konfigurasi --
                </option>

                @foreach ($configs as $config)

                    <option value="{{ $config->id }}" @selected($config->id === $configId)>
                        {{ $config->name }}

                        @if ($config->is_active)
                            (Aktif)
                        @endif
                    </option>

                @endforeach

            </select>

        </div>


        <div>

            <label class="mb-1 block text-sm font-medium">
                Golongan
            </label>

            <select
                wire:model.live="scoutLevelId"
                class="w-full rounded-lg border border-zinc-300 px-3 py-2 dark:border-zinc-700 dark:bg-zinc-800"
            >
                <option value="">Semua Golongan</option>

                @foreach ($scoutLevels as $scoutLevel)
                    <option value="{{ $scoutLevel->id }}">
                        {{ $scoutLevel->name }}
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


    @if ($selectedConfig)
        <p class="text-sm text-zinc-500">
            Siswa dinilai pada tampilan ini
            <span data-assessed-count="{{ collect($finalGrades)->filter(fn ($grade) => $grade->calculated_at)->count() }}" data-assessed-total="{{ $students->count() }}">
                {{ collect($finalGrades)->filter(fn ($grade) => $grade->calculated_at)->count() }} / {{ $students->count() }}
            </span>
        </p>
        <div
            class="overflow-x-auto
                   rounded-xl border
                   border-zinc-200
                   bg-white
                   dark:border-zinc-800
                   dark:bg-zinc-900"
        >

            <table class="w-full text-left text-sm">

                <thead>

                    <tr
                        class="border-b
                               border-zinc-200
                               text-zinc-500
                               dark:border-zinc-800"
                    >

                        <th class="p-3">
                            Siswa
                        </th>


                        @foreach (
                            $selectedConfig->items
                            as $item
                        )

                            <th class="min-w-36 p-3">

                                {{ $item->factor->name }}

                                <div class="text-xs font-normal">
                                    Bobot
                                    {{ number_format(
                                        $item->weight,
                                        2
                                    ) }}%

                                    ·

                                    {{ ($item->factor->source_type === 'attendance' || (int) $selectedConfig->participation_factor_id === (int) $item->assessment_factor_id)
                                        ? 'Otomatis'
                                        : 'Manual / rekap'
                                    }}
                                </div>

                            </th>

                        @endforeach


                        <th class="p-3">
                            Nilai Akhir
                        </th>

                        <th class="p-3">
                            Predikat
                        </th>



                    </tr>

                </thead>


                <tbody>

                    @forelse ($students as $student)

                        @php
                            $final =
                                $finalGrades->get(
                                    $student->id
                                );
                        @endphp


                        <tr
                            wire:key="score-student-{{ $configId }}-{{ $student->id }}"
                            data-assessed-record="{{ $student->id }}"
                            data-assessed="{{ $final?->calculated_at ? 1 : 0 }}"
                            class="border-b
                                   border-zinc-100
                                   dark:border-zinc-800"
                        >

                            <td class="p-3">

                                <div class="font-medium">
                                    {{ $student->name }}
                                </div>

                                <div class="text-xs text-zinc-500">
                                    {{ $student->nis }}
                                    @if ($final?->finalized_at)
                                        <flux:badge size="sm">Final</flux:badge>
                                    @endif
                                </div>

                            </td>


                            @foreach (
                                $selectedConfig->items
                                as $item
                            )

                                <td class="p-3">
                                    @php
                                        $automaticScore = $automaticScores->get($student->id)?->get($item->assessment_factor_id);
                                    @endphp

                                    @if (
                                        $automaticScore ||
                                        $item->factor->source_type
                                        !==
                                        'manual' || (int) $selectedConfig->participation_factor_id === (int) $item->assessment_factor_id
                                    )

                                        <div
                                            data-autosave-record="{{ $student->id }}"
                                            data-autosave-weight="{{ $item->weight }}"
                                            data-autosave-base='@json($automaticScore?->score ?? $scores[$student->id][$item->assessment_factor_id] ?? null)'
                                            class="rounded-lg
                                                   bg-zinc-100
                                                   px-3 py-2
                                                   font-semibold
                                                   dark:bg-zinc-800"
                                        >
                                            @php($automaticValue = $automaticScore?->score ?? $scores[$student->id][$item->assessment_factor_id] ?? null)
                                            {{ $automaticValue === null && config('attendance.verified_scoring') && $item->factor->source_type === 'attendance'
                                                ? 'Belum tersedia' : number_format($automaticValue ?? 0, 2) }}
                                        </div>

                                        <p class="mt-1 text-xs text-zinc-500">
                                            {{ match ($automaticScore?->source) {
                                                'activity_assessment' => 'Terkunci · Penilaian kegiatan',
                                                'participation' => 'Terkunci · Rekap keaktifan',
                                                'attendance' => 'Terkunci · Rekap absensi',
                                                default => 'Terkunci · Nilai otomatis',
                                            } }}
                                        </p>
                                        @if ($item->factor->source_type === 'attendance')
                                            <flux:button size="xs" variant="ghost" x-on:click="afterSave('explainAttendance', {{ $student->id }})">
                                                Detail Perhitungan
                                            </flux:button>
                                        @endif

                                    @else

                                        <input
                                            data-autosave-record="{{ $student->id }}" data-autosave-field="{{ $item->assessment_factor_id }}"
                                            data-autosave-weight="{{ $item->weight }}"
                                            data-autosave-base='@json($scores[$student->id][$item->assessment_factor_id] ?? null)'
                                            value="{{ $scores[$student->id][$item->assessment_factor_id] ?? '' }}"
                                            aria-label="{{ $item->factor->name }} ? {{ $student->name }}"
                                            @disabled($semesterLocked || $final?->finalized_at || ! auth()->user()->can('assessments.scores.manage'))
                                            type="number"
                                            min="0"
                                            max="100"
                                            step="0.01"
                                            placeholder=" "
                                            class="w-28 rounded-lg
                                                   border
                                                   border-zinc-300
                                                   placeholder-shown:bg-amber-50 dark:placeholder-shown:bg-amber-950/30
                                                   px-3 py-2
                                                   dark:border-zinc-700
                                                   dark:bg-zinc-800"
                                        >

                                        @error(
                                            "scores.{$student->id}.{$item->assessment_factor_id}"
                                        )

                                            <p class="mt-1 text-xs text-red-500">
                                                {{ $message }}
                                            </p>

                                        @enderror

                                    @endif

                                </td>

                            @endforeach


                            <td class="p-3 font-semibold" data-autosave-result="{{ $student->id }}" data-autosave-preview="{{ $student->id }}">
                                {{ $final?->calculated_at ? number_format($final->final_score, 2) : 'Belum Lengkap' }}
                            </td>
                            <td class="p-3">
                                <div class="font-semibold" data-autosave-grade="{{ $student->id }}">{{ $final?->letter_grade ?? '?' }}</div>
                                <div class="text-xs text-zinc-500" data-autosave-description="{{ $student->id }}">{{ $final?->description }}</div>
                                @can('assessments.scores.manage')
                                    @if (! $final?->finalized_at)
                                    <div data-autosave-description-action @if (! $final?->calculated_at) hidden @endif>
                                        <flux:button size="sm" x-on:click="afterSave('editDescription', {{ $student->id }})">Edit Deskripsi</flux:button>
                                    </div>
                                    @endif
                                    @if ($final?->manual_description !== null)
                                        <flux:text>Deskripsi khusus siswa</flux:text>
                                    @endif
                                @endcan
                            </td>
                        </tr>

                    @empty

                        <tr>
                            <td
                                colspan="20"
                                class="p-8 text-center
                                       text-zinc-500"
                            >
                                Tidak ada siswa.
                            </td>
                        </tr>

                    @endforelse

                </tbody>

            </table>

        </div>

    @endif

</div>
