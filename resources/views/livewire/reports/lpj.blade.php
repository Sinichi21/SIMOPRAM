<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-semibold text-zinc-900 dark:text-white">Laporan Pertanggungjawaban</h1>
        <p class="mt-1 text-sm text-zinc-500">Unduh LPJ kegiatan Pramuka per bulan atau per semester.</p>
    </div>
    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
        LPJ mengikuti format administrasi sekolah: laporan kegiatan bulanan, daftar hadir pembina, daftar hadir siswa per kelas, dan dokumentasi. LPJ semester dilengkapi cover, data kegiatan, dan lembar pengesahan.
    </div>
    <div class="grid gap-5 rounded-xl border border-zinc-200 bg-white p-5 md:grid-cols-2 dark:border-zinc-800 dark:bg-zinc-900">
        <div>
            <label class="mb-1 block text-sm font-medium">Tahun Ajaran</label>
            <select wire:model.live="academicYearId" class="w-full rounded-lg border border-zinc-300 px-3 py-2 dark:border-zinc-700 dark:bg-zinc-800">
                <option value="">-- Pilih --</option>
                @foreach ($academicYears as $year)<option value="{{ $year->id }}">{{ $year->name }}</option>@endforeach
            </select>
        </div>
        <div>
            <label class="mb-1 block text-sm font-medium">Semester</label>
            <select wire:model.live="semesterId" class="w-full rounded-lg border border-zinc-300 px-3 py-2 dark:border-zinc-700 dark:bg-zinc-800">
                <option value="">-- Pilih --</option>
                @foreach ($semesters as $semester)<option value="{{ $semester->id }}">{{ $semester->name }}</option>@endforeach
            </select>
        </div>
        <div>
            <label class="mb-1 block text-sm font-medium">Jenis LPJ</label>
            <select wire:model.live="periodType" class="w-full rounded-lg border border-zinc-300 px-3 py-2 dark:border-zinc-700 dark:bg-zinc-800">
                <option value="monthly">Bulanan</option><option value="semester">Semester</option>
            </select>
        </div>
        <div>
            <label class="mb-1 block text-sm font-medium">Pelaksana LPJ</label>
            <select wire:model.live="performerMode" class="w-full rounded-lg border border-zinc-300 px-3 py-2 dark:border-zinc-700 dark:bg-zinc-800">
                <option value="system">Pengaturan dokumen sekolah</option>
                <option value="coach">Pembina tertentu</option>
            </select>
        </div>
        @if ($performerMode === 'coach')
            <div>
                <label class="mb-1 block text-sm font-medium">Pembina</label>
                <select wire:model.live="coachId" class="w-full rounded-lg border border-zinc-300 px-3 py-2 dark:border-zinc-700 dark:bg-zinc-800">
                    <option value="">-- Pilih pembina --</option>
                    @foreach ($coaches as $coach)<option value="{{ $coach->id }}">{{ $coach->name }}</option>@endforeach
                </select>
            </div>
        @endif
        @if ($periodType === 'monthly')
            <div>
                <label class="mb-1 block text-sm font-medium">Bulan</label>
                <select wire:model.live="month" class="w-full rounded-lg border border-zinc-300 px-3 py-2 dark:border-zinc-700 dark:bg-zinc-800">
                    @foreach ($months as $monthNumber => $monthName)<option value="{{ $monthNumber }}">{{ $monthName }}</option>@endforeach
                </select>
            </div>
        @endif
        <div class="space-y-4 md:col-span-2">
            <flux:switch wire:model.live="manualStudentAttendance" label="Kehadiran siswa manual" description="Aktif: kolom kehadiran siswa dikosongkan untuk diisi/TTD langsung. Nonaktif: tercetak otomatis dari sistem." />
            <flux:switch wire:model.live="manualCoachAttendance" label="Kehadiran pembina manual" description="Aktif: kolom kehadiran pembina dikosongkan untuk diisi/TTD langsung. Nonaktif: tercetak otomatis dari sistem." />
            <flux:text>Penanda libur tetap tercetak pada kedua mode.</flux:text>
        </div>
        <div class="md:col-span-2 space-y-3">
            @can('reports.export')
                <button type="button" wire:click="checkReport" class="rounded-lg border border-zinc-300 px-4 py-2 text-sm font-medium dark:border-zinc-700">Periksa Data Sebelum Ekspor</button>
                @if ($preflightChecked)
                    @if (count($preflightWarnings))
                        <div role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
                            <p class="font-semibold">Perlu ditinjau ({{ count($preflightWarnings) }} temuan):</p>
                            <ul class="mt-2 list-disc space-y-1 pl-5">
                                @foreach ($preflightWarnings as $warning)<li>{{ $warning }}</li>@endforeach
                            </ul>
                            <p class="mt-2">Peringatan tidak mengubah data absensi. Periksa kegiatan terkait sebelum menerbitkan LPJ.</p>
                        </div>
                    @else
                        <p role="status" class="text-sm text-emerald-700 dark:text-emerald-300">Pemeriksaan selesai, tidak ditemukan masalah pada pemeriksaan dasar.</p>
                    @endif
                @endif
            @endcan
        </div>
        <div class="flex justify-end md:col-span-2">
            @can('reports.export')
                @if ($academicYearId && $semesterId && ($periodType === 'semester' || $month) && ($performerMode === 'system' || $coachId) && $preflightChecked)
                    <a href="{{ route('reports.lpj.pdf', array_filter(['review' => 1, 'academic_year_id' => $academicYearId, 'semester_id' => $semesterId, 'period_type' => $periodType, 'month' => $periodType === 'monthly' ? $month : null, 'coach_id' => $performerMode === 'coach' ? $coachId : null, 'manual_student_attendance' => (int) $manualStudentAttendance, 'manual_coach_attendance' => (int) $manualCoachAttendance], fn ($value) => $value !== null)) }}" target="_blank"
                       class="inline-flex items-center rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900" rel="noopener noreferrer">Download LPJ PDF</a>
                @else
                    <span class="text-sm text-zinc-500">Lengkapi periode lalu klik Periksa Data Sebelum Ekspor untuk mengunduh LPJ.</span>
                @endif
            @endcan
        </div>
    </div>
</div>
