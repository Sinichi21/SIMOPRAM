<div class="space-y-6">
    @if (session('status'))<p role="status" class="rounded-xl bg-emerald-50 p-4 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</p>@endif
    @error('publication')<p role="alert" class="text-red-600">{{ $message }}</p>@enderror

    <div>
        <h1 class="text-2xl font-semibold">
            Penilaian Kegiatan
        </h1>

        <p class="mt-1 text-sm text-zinc-500">
            Buat form penilaian untuk kegiatan Pramuka
            dengan mode individu maupun regu.
        </p>
    </div>

    <details class="rounded-xl border p-4">
        <summary class="cursor-pointer font-semibold">Input Poin Keaktifan per Kegiatan</summary>
        <div class="mt-3 grid gap-2 md:grid-cols-2">
            @foreach($activities as $activity)
                <a wire:key="participation-link-{{ $activity->id }}" wire:navigate href="{{ route('activity-participation.show', $activity->id) }}" class="rounded-lg border p-3 text-amber-700">{{ $activity->title }} — Poin Keaktifan</a>
            @endforeach
        </div>
    </details>


    @if (session('status'))

        <div
            class="rounded-lg border
                   border-green-200
                   bg-green-50
                   px-4 py-3
                   text-sm text-green-700
                   dark:border-green-900
                   dark:bg-green-950
                   dark:text-green-300"
        >
            {{ session('status') }}
        </div>

    @endif


    @can('activity_assessments.create')

        <form
            wire:submit="create"
            class="rounded-xl border
                   border-zinc-200
                   bg-white p-6
                   shadow-sm
                   dark:border-zinc-800
                   dark:bg-zinc-900"
        >

            <h2 class="text-lg font-semibold">
                Buat Form Penilaian
            </h2>
            <p class="mt-2 text-sm text-zinc-500">Untuk memasukkan nilai kegiatan khusus ke semester, pilih kegiatan dan faktor tujuan tanpa mencentang mode juri di bawah. Pastikan faktor tersebut memiliki bobot pada Pengaturan Penilaian. Absensi kegiatan khusus tidak digabung ke faktor kehadiran latihan rutin.</p>

            <label class="mt-4 flex items-center gap-2">
                <input type="checkbox" wire:model.live="isSpecial">
                Kegiatan khusus / lomba — dinilai juri, tidak masuk nilai semester
            </label>


            <div
                class="mt-5 grid gap-4
                       md:grid-cols-2"
            >

                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Kegiatan
                    </label>

                    <select
                        wire:model="activityId"
                        class="w-full rounded-lg
                               border border-zinc-300
                               bg-white px-3 py-2
                               dark:border-zinc-700
                               dark:bg-zinc-950"
                    >
                        <option value="">
                            -- Pilih Kegiatan --
                        </option>

                        @foreach ($activities as $activity)

                            <option value="{{ $activity->id }}">
                                {{ $activity->title }}

                                @if ($activity->start_at)
                                    -
                                    {{ $activity->start_at
                                        ->format('d-m-Y') }}
                                @endif
                            </option>

                        @endforeach
                    </select>

                    @error('activityId')
                        <p class="mt-1 text-sm text-red-600">
                            {{ $message }}
                        </p>
                    @enderror
                </div>


                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Faktor Tujuan (hanya untuk nilai semester)
                    </label>

                    <select
                        wire:model="assessmentFactorId"
                        @disabled($isSpecial)
                        class="w-full rounded-lg
                               border border-zinc-300
                               bg-white px-3 py-2
                               dark:border-zinc-700
                               dark:bg-zinc-950"
                    >
                        <option value="">
                            -- Pilih Faktor --
                        </option>

                        @foreach ($factors as $factor)

                            <option value="{{ $factor->id }}">
                                {{ $factor->name }}
                            </option>

                        @endforeach
                    </select>

                    @error('assessmentFactorId')
                        <p class="mt-1 text-sm text-red-600">
                            {{ $message }}
                        </p>
                    @enderror
                </div>


                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Nama Form
                    </label>

                    <input
                        type="text"
                        wire:model="title"
                        placeholder="Contoh: Praktik Tali-Temali"
                        class="w-full rounded-lg
                               border border-zinc-300
                               bg-white px-3 py-2
                               dark:border-zinc-700
                               dark:bg-zinc-950"
                    >

                    @error('title')
                        <p class="mt-1 text-sm text-red-600">
                            {{ $message }}
                        </p>
                    @enderror
                </div>


                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Mode Penilaian
                    </label>

                    <select
                        wire:model="mode"
                        class="w-full rounded-lg
                               border border-zinc-300
                               bg-white px-3 py-2
                               dark:border-zinc-700
                               dark:bg-zinc-950"
                    >
                        <option value="individual">
                            Individu
                        </option>

                        <option value="team">
                            Regu
                        </option>
                    </select>

                    @error('mode')
                        <p class="mt-1 text-sm text-red-600">
                            {{ $message }}
                        </p>
                    @enderror
                </div>

            </div>


            <div class="mt-4">

                <label class="mb-1 block text-sm font-medium">
                    Deskripsi
                </label>

                <textarea
                    wire:model="description"
                    rows="3"
                    class="w-full rounded-lg
                           border border-zinc-300
                           bg-white px-3 py-2
                           dark:border-zinc-700
                           dark:bg-zinc-950"
                ></textarea>

            </div>


            <div class="mt-5 flex justify-end">

                <button
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="create"
                    class="rounded-lg
                           bg-zinc-900
                           px-5 py-2.5
                           text-sm font-medium
                           text-white
                           dark:bg-white
                           dark:text-zinc-900"
                >
                    <span
                        wire:loading.remove
                        wire:target="create"
                    >
                        Buat Form
                    </span>

                    <span
                        wire:loading
                        wire:target="create"
                    >
                        Membuat...
                    </span>
                </button>

            </div>

        </form>

    @endcan


    <section
        class="rounded-xl border
               border-zinc-200
               bg-white
               shadow-sm
               dark:border-zinc-800
               dark:bg-zinc-900"
    >

        <div
            class="flex flex-col gap-3
                   border-b border-zinc-200
                   p-5
                   sm:flex-row
                   sm:items-center
                   sm:justify-between
                   dark:border-zinc-800"
        >

            <h2 class="font-semibold">
                Daftar Form Penilaian
            </h2>


            <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                <select
                    wire:model.live="assignmentFilter"
                    class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"
                >
                    <option value="mine">Ditugaskan ke Saya</option>
                    <option value="all">Semua Kegiatan</option>
                    <option value="coach">Pembina Tertentu</option>
                </select>

                @if ($assignmentFilter === 'coach')
                    <select
                        wire:model.live="filterCoachId"
                        class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"
                    >
                        <option value="">Pilih Pembina</option>
                        @foreach ($assignmentCoaches as $coach)
                            <option value="{{ $coach->id }}">{{ $coach->name }}</option>
                        @endforeach
                    </select>
                @endif

                <select
                    wire:model.live="scoutLevelId"
                    class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"
                >
                    <option value="">Semua Golongan</option>

                    @foreach ($scoutLevels as $scoutLevel)
                        <option value="{{ $scoutLevel->id }}">
                            {{ $scoutLevel->name }}
                        </option>
                    @endforeach
                </select>

                <input
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Cari form..."
                    class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"
                >
            </div>

        </div>


        <div class="overflow-x-auto">

            <table class="w-full text-sm">

                <thead
                    class="bg-zinc-50
                           dark:bg-zinc-950"
                >
                    <tr>
                        <th class="px-4 py-3 text-left">
                            Form
                        </th>

                        <th class="px-4 py-3 text-left">
                            Kegiatan
                        </th>

                        <th class="px-4 py-3 text-left">
                            Faktor
                        </th>

                        <th class="px-4 py-3 text-center">
                            Mode
                        </th>

                        <th class="px-4 py-3 text-center">
                            Status
                        </th>

                        <th class="px-4 py-3 text-right">
                            Aksi
                        </th>
                    </tr>
                </thead>


                <tbody
                    class="divide-y
                           divide-zinc-200
                           dark:divide-zinc-800"
                >

                    @forelse (
                        $assessments
                        as $assessment
                    )

                        <tr>
                            <td class="px-4 py-3 font-medium">
                                {{ $assessment->title }}
                            </td>

                            <td class="px-4 py-3">
                                {{ $assessment->activity?->title ?? '-' }}

                                <div class="text-xs text-zinc-500">
                                    {{ $assessment->activity?->scoutLevels->pluck('name')->join(', ') ?: 'Semua Golongan' }}
                                </div>
                            </td>

                            <td class="px-4 py-3">
                                {{ $assessment->is_special ? 'Kegiatan khusus — tidak masuk semester' : ($assessment->factor?->name ?? '-') }}
                            </td>

                            <td class="px-4 py-3 text-center">
                                {{ $assessment->mode === 'individual'
                                    ? 'Individu'
                                    : 'Regu' }}
                            </td>

                            <td class="px-4 py-3 text-center">

                                @if ($assessment->status === 'published')

                                    <span
                                        class="rounded-full
                                               bg-green-100
                                               px-2 py-1
                                               text-xs font-medium
                                               text-green-700
                                               dark:bg-green-950
                                               dark:text-green-300"
                                    >
                                        Published
                                    </span>

                                @else

                                    <span
                                        class="rounded-full
                                               bg-zinc-100
                                               px-2 py-1
                                               text-xs font-medium
                                               text-zinc-700
                                               dark:bg-zinc-800
                                               dark:text-zinc-300"
                                    >
                                        Draft
                                    </span>

                                @endif

                            </td>

                            <td class="px-4 py-3 text-right">
                                <div
                                    class="flex flex-wrap justify-end gap-3"
                                >

                                    @can('activity_assessments.publish')
                                        <button type="button" @if (! $assessment->results_published_at) data-autosave-confirm="{{ json_encode([\App\Support\AutosaveChanges::scope('activity', $assessment->id)]) }}" @endif wire:click="publishResults({{ $assessment->id }}, {{ $assessment->results_published_at ? 'false' : 'true' }})" wire:confirm="{{ $assessment->results_published_at ? 'Sembunyikan hasil dari halaman publik?' : 'Tampilkan nama peserta dan hasil penilaian pada detail kegiatan publik?' }}" wire:loading.attr="disabled" class="rounded-lg border border-zinc-300 px-3 py-2 text-sm">
                                            {{ $assessment->results_published_at ? 'Sembunyikan Hasil' : 'Publish Hasil' }}
                                        </button>
                                    @endcan
                                    <a
                                        href="{{ route(
                                            'activity-assessments.edit',
                                            $assessment->id
                                        ) }}"
                                        wire:navigate
                                        class="text-sm
                                            font-medium
                                            hover:underline"
                                    >
                                        Kelola
                                    </a>


                                    @if (
                                        $assessment->status
                                        === 'published'
                                    )

                                        @can(
                                            'activity_assessments.score'
                                        )

                                            <a
                                                href="{{ route(
                                                    $assessment->is_special ? 'activity-assessments.edit' : 'activity-assessments.score',
                                                    $assessment->id
                                                ) }}"
                                                wire:navigate
                                                class="text-sm
                                                    font-medium
                                                    text-green-700
                                                    hover:underline
                                                    dark:text-green-400"
                                            >
                                                Input Nilai
                                            </a>

                                        @endcan

                                    @endif

                                </div>

                            </td>
                        </tr>

                    @empty

                        <tr>
                            <td
                                colspan="6"
                                class="px-4 py-8
                                       text-center
                                       text-zinc-500"
                            >
                                Belum ada form penilaian kegiatan.
                            </td>
                        </tr>

                    @endforelse

                </tbody>

            </table>

        </div>

    </section>

</div>
