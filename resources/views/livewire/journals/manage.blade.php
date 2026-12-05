@php
    use Illuminate\Support\Facades\Storage;
@endphp

<div class="space-y-6" x-data="autosave" x-on:input="edit($event.target)"
    x-on:focusout="if ($event.target.matches('[data-autosave-field]')) flush()">
    @php
        $autosaveDraft = ($journal === null || $journal->status === 'draft')
            && auth()->user()->can($journal ? 'journals.update' : 'journals.create');
    @endphp
    @if ($autosaveDraft)
        <div data-autosave-scope="{{ \App\Support\AutosaveChanges::scope('journal', $activity->id) }}">
            <x-autosave-status />
        </div>
    @endif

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


    {{-- HEADER --}}

    <div
        class="flex flex-col gap-4
               md:flex-row
               md:items-start
               md:justify-between"
    >

        <div>

            <h1 class="text-2xl font-semibold">
                Jurnal Kegiatan
            </h1>

            <p class="mt-1 text-sm text-zinc-500">
                {{ $activity->title }}
            </p>

            <p class="mt-1 text-sm text-zinc-500">

                {{ $activity->start_at
                    ->format('d-m-Y H:i')
                }}

                @if ($activity->location)
                    · {{ $activity->location }}
                @endif

            </p>

        </div>


        @if ($journal)

            <div>

                @if (
                    $journal->status ===
                    'published'
                )

                    <span
                        class="rounded-full
                               bg-green-100
                               px-3 py-1
                               text-sm font-medium
                               text-green-700"
                    >
                        Dipublikasikan
                    </span>

                @else

                    <span
                        class="rounded-full
                               bg-amber-100
                               px-3 py-1
                               text-sm font-medium
                               text-amber-700"
                    >
                        Draft
                    </span>

                @endif

            </div>

        @endif

    </div>


    {{-- INFORMASI AGENDA --}}

    <div
        class="grid gap-4
               md:grid-cols-3"
    >

        <div
            class="rounded-xl border
                   border-zinc-200
                   bg-white p-4
                   dark:border-zinc-800
                   dark:bg-zinc-900"
        >
            <div class="text-xs text-zinc-500">
                Tahun Ajaran
            </div>

            <div class="mt-1 font-semibold">
                {{ $activity
                    ->academicYear
                    ?->name ?? '-'
                }}
            </div>
        </div>


        <div
            class="rounded-xl border
                   border-zinc-200
                   bg-white p-4
                   dark:border-zinc-800
                   dark:bg-zinc-900"
        >
            <div class="text-xs text-zinc-500">
                Semester
            </div>

            <div class="mt-1 font-semibold">
                {{ $activity
                    ->semester
                    ?->name ?? '-'
                }}
            </div>
        </div>


        <div
            class="rounded-xl border
                   border-zinc-200
                   bg-white p-4
                   dark:border-zinc-800
                   dark:bg-zinc-900"
        >
            <div class="text-xs text-zinc-500">
                Pembina
            </div>

            <div class="mt-1 font-semibold">
                {{ $activity
                    ->coaches
                    ->pluck('name')
                    ->join(', ')
                    ?: '-'
                }}
            </div>
        </div>

    </div>


    {{-- FORM --}}

    <form
        x-on:submit.prevent="afterSave('save')"
        class="rounded-xl border
               border-zinc-200
               bg-white p-6
               shadow-sm
               dark:border-zinc-800
               dark:bg-zinc-900"
    >

        <div>

            <label class="mb-1 block text-sm font-medium">
                Sesi Absensi
            </label>

            <select
                wire:model.live="attendance_session_id"
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >
                <option value="">
                    -- Tidak menggunakan absensi --
                </option>

                @foreach (
                    $attendanceSessions as $session
                )

                    <option value="{{ $session->id }}">
                        {{ $session->name }}
                        -
                        {{ $session->open_at
                            ->format('d-m-Y H:i')
                        }}
                    </option>

                @endforeach

            </select>

            @error('attendance_session_id')
                <p class="mt-1 text-sm text-red-500">
                    {{ $message }}
                </p>
            @enderror

        </div>


        {{-- Statistik --}}

        @if ($attendance_session_id)

            <div
                class="mt-5 grid gap-3
                       sm:grid-cols-2
                       lg:grid-cols-7"
            >

                @php
                    $stats = [
                        'Peserta' =>
                            $attendanceStats[
                                'participants'
                            ],

                        'Hadir' =>
                            $attendanceStats[
                                'present'
                            ],

                        'Terlambat' =>
                            $attendanceStats[
                                'late'
                            ],

                        'Sakit' =>
                            $attendanceStats[
                                'sick'
                            ],

                        'Izin' =>
                            $attendanceStats[
                                'excused'
                            ],

                        'Alpa' =>
                            $attendanceStats[
                                'absent'
                            ],

                        'Belum Dicatat' =>
                            $attendanceStats[
                                'unrecorded'
                            ],
                    ];
                @endphp


                @foreach (
                    $stats as $label => $value
                )

                    <div
                        class="rounded-lg border
                               border-zinc-200
                               p-3 text-center
                               dark:border-zinc-700"
                    >

                        <div
                            class="text-2xl
                                   font-semibold"
                        >
                            {{ $value }}
                        </div>

                        <div
                            class="mt-1 text-xs
                                   text-zinc-500"
                        >
                            {{ $label }}
                        </div>

                    </div>

                @endforeach

            </div>

        @endif


        <div class="mt-6">

            <label class="mb-1 block text-sm font-medium">
                Tujuan Kegiatan
            </label>

            <textarea

                @if ($autosaveDraft)
                    data-autosave-record="{{ $activity->id }}" data-autosave-field="objective"
                    data-autosave-base="{{ json_encode($objective) }}"
                @else wire:model="objective" @endif
                rows="3"
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >{{ $objective }}</textarea>

        </div>


        <div class="mt-4">

            <label class="mb-1 block text-sm font-medium">
                Materi
            </label>

            <textarea

                @if ($autosaveDraft)
                    data-autosave-record="{{ $activity->id }}" data-autosave-field="material"
                    data-autosave-base="{{ json_encode($material) }}"
                @else wire:model="material" @endif
                rows="4"
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >{{ $material }}</textarea>

        </div>


        <div class="mt-4">

            <label class="mb-1 block text-sm font-medium">
                Uraian Pelaksanaan *
            </label>

            <textarea

                @if ($autosaveDraft)
                    data-autosave-record="{{ $activity->id }}" data-autosave-field="activity_description"
                    data-autosave-base="{{ json_encode($activity_description) }}"
                @else wire:model="activity_description" @endif
                rows="6"
                class="w-full rounded-lg
                       border border-zinc-300
                       px-3 py-2
                       dark:border-zinc-700
                       dark:bg-zinc-800"
            >{{ $activity_description }}</textarea>

            @error('activity_description')
                <p class="mt-1 text-sm text-red-500">
                    {{ $message }}
                </p>
            @enderror

        </div>


        <div
            class="mt-4 grid gap-4
                   md:grid-cols-2"
        >

            <div>
                <label class="mb-1 block text-sm font-medium">
                    Hasil Kegiatan
                </label>

                <textarea

                @if ($autosaveDraft)
                    data-autosave-record="{{ $activity->id }}" data-autosave-field="result"
                    data-autosave-base="{{ json_encode($result) }}"
                @else wire:model="result" @endif
                    rows="4"
                    class="w-full rounded-lg
                           border border-zinc-300
                           px-3 py-2
                           dark:border-zinc-700
                           dark:bg-zinc-800"
                >{{ $result }}</textarea>
            </div>


            <div>
                <label class="mb-1 block text-sm font-medium">
                    Evaluasi
                </label>

                <textarea

                @if ($autosaveDraft)
                    data-autosave-record="{{ $activity->id }}" data-autosave-field="evaluation"
                    data-autosave-base="{{ json_encode($evaluation) }}"
                @else wire:model="evaluation" @endif
                    rows="4"
                    class="w-full rounded-lg
                           border border-zinc-300
                           px-3 py-2
                           dark:border-zinc-700
                           dark:bg-zinc-800"
                >{{ $evaluation }}</textarea>
            </div>

        </div>


        <div
            class="mt-4 grid gap-4
                   md:grid-cols-2"
        >

            <div>
                <label class="mb-1 block text-sm font-medium">
                    Tindak Lanjut
                </label>

                <textarea

                @if ($autosaveDraft)
                    data-autosave-record="{{ $activity->id }}" data-autosave-field="follow_up"
                    data-autosave-base="{{ json_encode($follow_up) }}"
                @else wire:model="follow_up" @endif
                    rows="4"
                    class="w-full rounded-lg
                           border border-zinc-300
                           px-3 py-2
                           dark:border-zinc-700
                           dark:bg-zinc-800"
                >{{ $follow_up }}</textarea>
            </div>


            <div>
                <label class="mb-1 block text-sm font-medium">
                    Catatan
                </label>

                <textarea

                @if ($autosaveDraft)
                    data-autosave-record="{{ $activity->id }}" data-autosave-field="notes"
                    data-autosave-base="{{ json_encode($notes) }}"
                @else wire:model="notes" @endif
                    rows="4"
                    class="w-full rounded-lg
                           border border-zinc-300
                           px-3 py-2
                           dark:border-zinc-700
                           dark:bg-zinc-800"
                >{{ $notes }}</textarea>
            </div>

        </div>


        {{-- Upload --}}

        @can('journals.attachments')

            <div class="mt-6">

                <x-file-upload model="attachments" label="Lampiran Jurnal Kegiatan" multiple :max-files="10" :max-kb="8192" accept=".jpg,.jpeg,.png,.pdf,.doc,.docx" />

            </div>

        @endcan


        <div class="mt-6 flex gap-2">

            <button
                type="submit"
                class="rounded-lg
                       bg-zinc-900
                       px-4 py-2
                       text-sm font-medium
                       text-white
                       dark:bg-white
                       dark:text-zinc-900
                       disabled:opacity-50"
            >
                Simpan Jurnal
            </button>

        </div>

    </form>


    {{-- LAMPIRAN TERSIMPAN --}}

    @if (
        $journal &&
        $journal->attachments->isNotEmpty()
    )

        <div
            class="rounded-xl border
                   border-zinc-200
                   bg-white p-6
                   dark:border-zinc-800
                   dark:bg-zinc-900"
        >

            <h2 class="mb-4 text-lg font-semibold">
                Lampiran tersimpan
            </h2>


            <div class="space-y-2">

                @foreach (
                    $journal->attachments
                    as $attachment
                )

                    <div
                        class="flex items-center
                               justify-between
                               rounded-lg border
                               border-zinc-200
                               p-3
                               dark:border-zinc-700"
                    >

                        <div>

                            <a
                                href="{{ route('journals.attachments.show', $attachment) }}"
                                target="_blank"
                                class="font-medium underline"
                             rel="noopener noreferrer">
                                {{ $attachment->original_name }}
                            </a>

                            <div
                                class="mt-1 text-xs
                                       text-zinc-500"
                            >
                                {{ number_format(
                                    $attachment->size_bytes
                                    / 1024,
                                    1
                                ) }}
                                KB ? Tersimpan
                            </div>

                        </div>


                        @can('journals.attachments')

                            <button data-action-tone="danger"
                                type="button"
                                wire:click="
                                    deleteAttachment(
                                        {{ $attachment->id }}
                                    )
                                "
                                wire:confirm="
                                    Hapus lampiran ini?
                                "
                                class="text-sm text-red-600"
                            >
                                Hapus
                            </button>

                        @endcan

                    </div>

                @endforeach

            </div>

        </div>

    @endif


    {{-- PUBLIKASI --}}

    @if ($journal || $autosaveDraft)

        @can('journals.publish')

            <div
                class="rounded-xl border
                       border-zinc-200
                       bg-white p-6
                       dark:border-zinc-800
                       dark:bg-zinc-900"
            >

                @if (
                    ! $journal || $journal->status === 'draft'
                )

                    <button
                        type="button"
                        x-show="$wire.journalId"
                        x-on:click="if (confirm('Publikasikan jurnal ini?')) afterSave('publish')" data-upload-guard
                        class="rounded-lg
                               bg-green-600
                               px-4 py-2
                               text-sm font-medium
                               text-white"
                    >
                        Publikasikan Jurnal
                    </button>

                @else

                    <button
                        type="button"
                        wire:click="returnToDraft"
                        wire:confirm="
                            Kembalikan jurnal ke draft?
                        "
                        class="rounded-lg border
                               border-zinc-300
                               px-4 py-2
                               text-sm"
                    >
                        Kembalikan ke Draft
                    </button>

                @endif

            </div>

        @endcan

    @endif

</div>
