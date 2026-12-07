<div class="space-y-6">

    @if (session('success'))
        <div
            class="rounded-lg border border-green-200
                   bg-green-50 p-4 text-sm text-green-700
                   dark:border-green-900
                   dark:bg-green-950
                   dark:text-green-300"
        >
            {{ session('success') }}
        </div>
    @endif


    <div>
        <h1 class="text-2xl font-semibold">
            Absensi
        </h1>

        <p class="mt-1 text-sm text-zinc-500">
            {{ $activity->title }}
        </p>
    </div>


    {{-- FORM SESI --}}
    @can('attendance_sessions.manage')

        <form
            wire:submit="saveSession"
            class="rounded-xl border border-zinc-200
                   bg-white p-6 shadow-sm
                   dark:border-zinc-800 dark:bg-zinc-900"
        >

            <h2 class="mb-5 text-lg font-semibold">
                {{ $editingSessionId
                    ? 'Edit Sesi Absensi'
                    : 'Buat Sesi Absensi'
                }}
            </h2>

            <div class="grid gap-4 md:grid-cols-2">
                <div class="md:col-span-2">
                    <p class="text-sm text-zinc-500">
                        @if ($activity->scoutLevels->isNotEmpty())
                            Peserta otomatis dibatasi pada golongan {{ $activity->scoutLevels->pluck('name')->join(', ') }}
                            sesuai tahun ajaran kegiatan. Pilihan kelas atau regu mempersempit peserta dalam golongan tersebut.
                        @else
                            Kegiatan ini terbuka untuk semua golongan. Pilih kelas, regu, atau golongan untuk membatasi peserta sesi.
                        @endif
                    </p>
                    @if ($errors->any())
                        <ul class="mt-2 text-sm text-red-600">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Nama Sesi
                    </label>

                    <input
                        type="text"
                        wire:model="name"
                        class="w-full rounded-lg border
                               border-zinc-300 px-3 py-2
                               dark:border-zinc-700
                               dark:bg-zinc-800"
                    >
                </div>


                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Peserta
                    </label>

                    <select
                        wire:model.live="participant_scope"
                        class="w-full rounded-lg border
                               border-zinc-300 px-3 py-2
                               dark:border-zinc-700
                               dark:bg-zinc-800"
                    >
                        <option value="all">
                            Semua Siswa Aktif Sesuai Golongan Kegiatan
                        </option>

                        <option value="classroom">
                            Berdasarkan Kelas
                        </option>

                        <option value="scout_unit">
                            Berdasarkan Regu / Barung
                        </option>
                        <option value="scout_level">Berdasarkan Golongan</option>
                    </select>
                </div>


                @if ($participant_scope !== 'all')
                    <div wire:key="session-target-{{ $participant_scope }}">
                        <label class="mb-1 block text-sm font-medium">
                            {{ match ($participant_scope) {
                                'classroom' => 'Kelas',
                                'scout_unit' => 'Regu / Barung',
                                default => 'Golongan Pramuka',
                            } }}
                        </label>
                        <select
                            wire:model.live="participant_scope_id"
                            wire:key="session-target-options-{{ $participant_scope }}"
                            class="w-full rounded-lg border border-zinc-300 px-3 py-2 dark:border-zinc-700 dark:bg-zinc-800"
                        >
                            <option value="">-- Pilih Target Peserta --</option>
                            @forelse (match ($participant_scope) {
                                'classroom' => $classrooms,
                                'scout_unit' => $scoutUnits,
                                default => $scoutLevels,
                            } as $targetOption)
                                <option value="{{ $targetOption->id }}">{{ $targetOption->name }}</option>
                            @empty
                                <option disabled>Belum ada pilihan aktif yang sesuai kegiatan ini.</option>
                            @endforelse
                        </select>
                    </div>
                @endif


                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Dibuka
                    </label>

                    <input
                        type="datetime-local"
                        wire:model="open_at"
                        class="w-full rounded-lg border
                               border-zinc-300 px-3 py-2"
                    >
                </div>


                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Batas Terlambat
                    </label>

                    <input
                        type="datetime-local"
                        wire:model="late_after"
                        class="w-full rounded-lg border
                               border-zinc-300 px-3 py-2"
                    >
                </div>


                <div>
                    <label class="mb-1 block text-sm font-medium">
                        Ditutup
                    </label>

                    <input
                        type="datetime-local"
                        wire:model="close_at"
                        class="w-full rounded-lg border
                               border-zinc-300 px-3 py-2"
                    >
                </div>

            </div>


            <div class="mt-5 flex flex-wrap gap-5">

                <label class="flex items-center gap-2">
                    <input
                        type="checkbox"
                        wire:model="allow_manual"
                    >

                    <span class="text-sm">
                        Absensi Manual
                    </span>
                </label>

                <label class="flex items-center gap-2">
                    <input
                        type="checkbox"
                        wire:model.live="allow_self_checkin"
                    >

                    <span class="text-sm">
                        Absensi Mandiri GPS
                    </span>
                </label>

                <label class="flex items-center gap-2">
                    <input
                        type="checkbox"
                        wire:model="is_active"
                    >

                    <span class="text-sm">
                        Sesi Aktif
                    </span>
                </label>

            </div>


            @if ($allow_self_checkin)

                <div
                    class="mt-6 grid gap-4
                           border-t border-zinc-200
                           pt-6 md:grid-cols-4"
                >

                    <div>
                        <label class="mb-1 block text-sm">
                            Latitude
                        </label>

                        <input
                            wire:model="latitude"
                            type="number"
                            step="0.0000001"
                            class="w-full rounded-lg border
                                   border-zinc-300 px-3 py-2"
                        >
                    </div>

                    <div>
                        <label class="mb-1 block text-sm">
                            Longitude
                        </label>

                        <input
                            wire:model="longitude"
                            type="number"
                            step="0.0000001"
                            class="w-full rounded-lg border
                                   border-zinc-300 px-3 py-2"
                        >
                    </div>

                    <div>
                        <label class="mb-1 block text-sm">
                            Radius (meter)
                        </label>

                        <input
                            wire:model="radius_m"
                            type="number"
                            class="w-full rounded-lg border
                                   border-zinc-300 px-3 py-2"
                        >
                    </div>

                    <div>
                        <label class="mb-1 block text-sm">
                            Akurasi Maks. GPS
                        </label>

                        <input
                            wire:model="max_accuracy_m"
                            type="number"
                            class="w-full rounded-lg border
                                   border-zinc-300 px-3 py-2"
                        >
                    </div>

                </div>

            @endif


            <div class="mt-6 flex gap-2">

                <button
                    type="submit"
                    class="rounded-lg bg-zinc-900
                           px-4 py-2 text-sm font-medium
                           text-white dark:bg-white
                           dark:text-zinc-900"
                >
                    {{ $editingSessionId
                        ? 'Simpan Perubahan'
                        : 'Buat Sesi'
                    }}
                </button>

                @if ($editingSessionId)

                    <button
                        type="button"
                        wire:click="cancelEdit"
                        class="rounded-lg border
                               border-zinc-300 px-4 py-2"
                    >
                        Batal
                    </button>

                @endif

            </div>

        </form>

    @endcan


    {{-- SESI --}}
    <div
        class="rounded-xl border border-zinc-200
               bg-white p-6 shadow-sm
               dark:border-zinc-800 dark:bg-zinc-900"
    >

        <h2 class="mb-4 text-lg font-semibold">
            Sesi Absensi
        </h2>

        @error('sessions')
            <p class="mb-4 text-sm text-red-600 dark:text-red-400">
                {{ $message }}
            </p>
        @enderror

        @can('attendance_sessions.manage')
            <div class="mb-4 flex flex-wrap items-end gap-2">
                <flux:input label="Alasan rekonsiliasi" wire:model="reconciliationReason" maxlength="500" />
                <flux:button type="button" wire:click="reconcile('verify')">Verifikasi Sesi Terpilih</flux:button>
            </div>
            <flux:error name="reconciliation" />
            <flux:error name="semester" />
            <flux:error name="verificationSessions" />
        @endcan
        <div class="space-y-3">

            @forelse ($sessions as $session)

                <div
                    wire:key="attendance-session-{{ $session->id }}"
                    class="flex flex-col gap-3
                           rounded-lg border border-zinc-200
                           p-4 md:flex-row
                           md:items-center md:justify-between"
                >

                    <div>
                        <div class="font-semibold">
                            @can('attendance_sessions.manage')
                                @if ($session->execution_status === 'completed')
                                    <input type="checkbox" wire:model="verificationSessions" value="{{ $session->id }}" aria-label="Verifikasi {{ $session->name }}">
                                @endif
                            @endcan
                            {{ $session->name }}
                            <span class="ml-1 text-xs font-normal">{{ match ($session->execution_status) {
                                'completed' => 'Terlaksana',
                                'verified' => 'Terverifikasi',
                                'cancelled' => 'Dibatalkan',
                                default => 'Pelaksanaan belum dikonfirmasi',
                            } }}</span>

                            <span
                                class="ml-2 inline-flex rounded-full px-2 py-0.5 text-xs font-medium
                                    {{ $session->is_active
                                        ? 'bg-green-100 text-green-700 dark:bg-green-950 dark:text-green-300'
                                        : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300' }}"
                            >
                                {{ $session->is_active ? 'Aktif' : 'Nonaktif' }}
                            </span>
                        </div>

                        <div class="mt-1 text-sm text-zinc-500">
                            {{ $session->open_at->format('d-m-Y H:i') }}
                            -
                            {{ $session->close_at->format('H:i') }}

                            ·

                            {{ $session->participants_count }}
                            peserta
                        </div>
                    </div>


                    <div class="flex gap-2">

                        <button data-action-tone="view"
                            type="button"
                            wire:click="selectSession({{ $session->id }})"
                            class="rounded-lg bg-zinc-900
                                   px-3 py-2 text-sm text-white"
                        >
                            Kelola Kehadiran
                        </button>

                        @can('attendance_sessions.manage')
                            @if (! in_array($session->execution_status, ['completed', 'verified', 'cancelled'], true))

                            <button data-action-tone="status"
                                type="button"
                                wire:click="toggleSession({{ $session->id }})"
                                wire:confirm="{{ $session->is_active
                                    ? 'Tutup akses presensi sesi ini?'
                                    : 'Aktifkan kembali sesi ini?' }}"
                                class="rounded-lg border px-3 py-2 text-sm
                                    {{ $session->is_active
                                        ? 'border-red-300 text-red-700 dark:border-red-800 dark:text-red-300'
                                        : 'border-green-300 text-green-700 dark:border-green-800 dark:text-green-300' }}"
                            >
                                {{ $session->is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                            </button>

                            <button data-action-tone="edit"
                                type="button"
                                wire:click="editSession({{ $session->id }})"
                                class="rounded-lg border
                                       border-zinc-300 px-3 py-2 text-sm"
                            >
                                Edit
                            </button>

                            @endif
                        @endcan

                    </div>

                </div>

            @empty

                <p class="text-sm text-zinc-500">
                    Belum ada sesi absensi.
                </p>

            @endforelse

        </div>

    </div>


    {{-- ABSENSI MANUAL --}}
    @if ($selectedSession)
        <div class="flex flex-wrap items-end gap-2">
            @can('attendance_sessions.manage')
                @if (! in_array($selectedSession->execution_status, ['completed', 'verified', 'cancelled'], true))
                    <flux:input type="datetime-local" label="Tanggal dan waktu aktual" wire:model="actualAt" />
                    <flux:button wire:click="reconcile('complete')">Konfirmasi Terlaksana</flux:button>
                @elseif ($selectedSession->execution_status === 'completed')
                    <flux:input type="datetime-local" label="Tanggal dan waktu aktual" wire:model="actualAt" />
                    <flux:button wire:click="reconcile('correct_date')">Koreksi Waktu Aktual</flux:button>
                @endif
                @if (! in_array($selectedSession->execution_status, ['verified', 'cancelled'], true))
                    <flux:button wire:click="reconcile('cancel')" wire:confirm="Batalkan pelaksanaan sesi terpilih?">Batalkan Sesi</flux:button>
                @elseif ($selectedSession->execution_status === 'verified')
                    <flux:button wire:click="reconcile('reopen')">Buka untuk Koreksi</flux:button>
                @endif
            @endcan
            @can('attendance.manual')
                @if ($selectedSession->execution_status === 'completed' && $selectedSession->allow_manual)
                    <flux:button wire:click="reconcileMissing" wire:confirm="Sudah meninjau semua peserta? Seluruh presensi kosong pada sesi ini akan ditandai alpa.">Konfirmasi Presensi Kosong sebagai Alpa</flux:button>
                @endif
            @endcan
        </div>
        <div class="flex flex-wrap gap-3">
            <flux:button :href="route('attendances.print', [$activity->id, $selectedSession->id, 'blank' => 1, 'review' => 1])" target="_blank" rel="noopener noreferrer">Cetak form absensi sesi</flux:button>
            <flux:button :href="route('attendances.print', [$activity->id, $selectedSession->id, 'blank' => 0, 'review' => 1])" target="_blank" rel="noopener noreferrer">Cetak rekap absensi sesi</flux:button>
        </div>

        <div
            class="rounded-xl border border-zinc-200
                   bg-white p-6 shadow-sm
                   dark:border-zinc-800 dark:bg-zinc-900"
        >

            <div class="mb-5">
                <h2 class="text-lg font-semibold">
                    Kehadiran:
                    {{ $selectedSession->name }}
                </h2>

                <p class="mt-1 text-sm text-zinc-500">
                    Klik status untuk mencatat
                    atau memperbarui kehadiran.
                </p>
            </div>


            <div class="mb-4 grid gap-3 md:grid-cols-2">
                <input
                    type="search"
                    wire:model.live.debounce.300ms="participantSearch"
                    placeholder="Cari siswa atau NIS..."
                    class="w-full rounded-lg border
                           border-zinc-300 px-3 py-2
                           dark:border-zinc-700 dark:bg-zinc-800"
                >

                <select
                    wire:model.live="participantClassroomId"
                    class="w-full rounded-lg border
                           border-zinc-300 px-3 py-2
                           dark:border-zinc-700 dark:bg-zinc-800"
                >
                    <option value="">Semua Kelas</option>

                    @foreach ($participantClassrooms as $classroom)
                        <option value="{{ $classroom->id }}">
                            {{ $classroom->name }}
                        </option>
                    @endforeach
                </select>
            </div>


            <div class="overflow-x-auto">

                <table class="w-full text-left text-sm">

                    <thead>
                        <tr class="border-b text-zinc-500">
                            <th class="p-3">Siswa</th>
                            <th class="p-3">Kelas</th>
                            <th class="p-3">Status</th>
                            <th class="p-3">Waktu</th>
                            <th class="p-3">Aksi</th>
                        </tr>
                    </thead>

                    <tbody>

                        @foreach ($participants as $participant)

                            @php
                                $attendance =
                                    $attendanceByStudent->get(
                                        $participant->student_id
                                    );
                            @endphp

                            <tr class="border-b">

                                <td class="p-3">
                                    <div class="font-medium">
                                        {{ $participant->student->name }}
                                    </div>

                                    <div class="text-xs text-zinc-500">
                                        NIS:
                                        {{ $participant->student->nis }}
                                    </div>
                                </td>

                                <td class="p-3">
                                    {{ $participant->student->enrollments
                                        ->first()?->classroom?->name ?? '-' }}
                                </td>


                                <td class="p-3">
                                    {{ $attendance?->status ?? '-' }}
                                </td>


                                <td class="p-3">
                                    {{ $attendance?->checked_in_at
                                        ?->format('H:i:s')
                                        ?? '-'
                                    }}
                                </td>


                                <td class="p-3">

                                    @can('attendance.manual')

                                        <div class="flex flex-wrap gap-1">

                                            <button data-action-tone="present"
                                                wire:click="mark(
                                                    {{ $participant->student_id }},
                                                    'present'
                                                )"
                                                class="rounded border px-2 py-1"
                                            >
                                                Hadir
                                            </button>

                                            <button data-action-tone="late"
                                                wire:click="mark(
                                                    {{ $participant->student_id }},
                                                    'late'
                                                )"
                                                class="rounded border px-2 py-1"
                                            >
                                                Terlambat
                                            </button>

                                            <button data-action-tone="sick"
                                                wire:click="mark(
                                                    {{ $participant->student_id }},
                                                    'sick'
                                                )"
                                                class="rounded border px-2 py-1"
                                            >
                                                Sakit
                                            </button>

                                            <button data-action-tone="excused"
                                                wire:click="mark(
                                                    {{ $participant->student_id }},
                                                    'excused'
                                                )"
                                                class="rounded border px-2 py-1"
                                            >
                                                Izin
                                            </button>

                                            <button data-action-tone="absent"
                                                wire:click="mark(
                                                    {{ $participant->student_id }},
                                                    'absent'
                                                )"
                                                class="rounded border px-2 py-1"
                                            >
                                                Alpa
                                            </button>

                                        </div>

                                    @endcan

                                </td>

                            </tr>

                        @endforeach

                    </tbody>

                </table>

            </div>

        </div>

    @endif

</div>
