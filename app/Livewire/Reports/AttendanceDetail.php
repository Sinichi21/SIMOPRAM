<?php

namespace App\Livewire\Reports;

use App\Exports\ReportViewExport;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\AttendanceSessionParticipant;
use App\Models\Classroom;
use App\Models\Semester;
use App\Models\Student;
use App\Services\AttendanceCalculation;
use App\Services\AttendanceWeightService;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AttendanceDetail extends Component
{
    private const BLOCK_SIZE = 50;

    private const TOTALS = ['present' => 'Hadir', 'late' => 'Terlambat', 'sick' => 'Sakit', 'excused' => 'Izin',
        'absent' => 'Alpa', 'unrecorded' => 'Belum diabsen', 'participants' => 'Sesi wajib', 'percentage' => '% Hadir',
        'weighted' => '% Bobot', 'completeness' => '% Lengkap'];

    public ?int $academicYearId = null;

    public ?int $semesterId = null;

    public ?int $classroomId = null;

    public string $period = 'semester';

    public string $activityType = 'regular';

    public string $startDate = '';

    public string $endDate = '';

    public string $search = '';

    public const TYPES = ['regular' => 'Latihan rutin', 'all' => 'Semua kegiatan', 'special' => 'Semua kegiatan khusus', 'training' => 'Pelatihan', 'ceremony' => 'Upacara', 'camp' => 'Perkemahan', 'competition' => 'Lomba', 'service' => 'Bakti sosial', 'other' => 'Lainnya'];

    public const STATUSES = ['present' => 'H', 'late' => 'T', 'sick' => 'S', 'excused' => 'I', 'absent' => 'A', 'unrecorded' => '?'];

    public function mount(): void
    {
        $this->authorizeReport();
        $this->academicYearId = AcademicYear::query()->where('is_active', true)->value('id');
        $this->updatedAcademicYearId();
    }

    protected function authorizeReport(): void
    {
        abort_unless(auth()->user()?->can('reports.attendance.view'), 403);
        abort_unless(app(SchoolContext::class)->id(), 409);
    }

    public function updatedAcademicYearId(): void
    {
        $year = AcademicYear::query()->find($this->academicYearId);
        $this->semesterId = $year ? Semester::query()->where('academic_year_id', $year->id)->where('is_active', true)->value('id') : null;
        $this->classroomId = null;
        $this->startDate = $year?->start_date?->toDateString() ?? '';
        $this->endDate = $year?->end_date?->toDateString() ?? '';
    }

    protected function reportData(bool $export = false, ?int $offset = null): array
    {
        $this->authorizeReport();
        $empty = ['groups' => collect(), 'rows' => collect(), 'total' => 0, 'sessionCount' => 0, 'filterError' => null];
        $year = AcademicYear::query()->find($this->academicYearId);
        if (! $year || ! in_array($this->period, ['semester', 'year', 'range'], true) || ! array_key_exists($this->activityType, self::TYPES)) {
            return [...$empty, 'filterError' => 'Pilih tahun ajaran dan periode yang valid.'];
        }
        $semester = $this->period === 'semester' ? Semester::query()->where('academic_year_id', $year->id)->find($this->semesterId) : null;
        if ($this->period === 'semester' && ! $semester) {
            return [...$empty, 'filterError' => 'Pilih semester untuk menampilkan rekap.'];
        }
        if ($this->classroomId && ! Classroom::query()->whereKey($this->classroomId)->exists()) {
            return [...$empty, 'filterError' => 'Kelas tidak tersedia di sekolah aktif.'];
        }
        $start = $semester?->start_date?->toDateString() ?? $year->start_date->toDateString();
        $end = $semester?->end_date?->toDateString() ?? $year->end_date->toDateString();
        if ($this->period === 'range') {
            $validator = Validator::make(['start' => $this->startDate, 'end' => $this->endDate], [
                'start' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$start, 'before_or_equal:'.$end],
                'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start', 'before_or_equal:'.$end],
            ]);
            if ($validator->fails()) {
                return [...$empty, 'filterError' => 'Pilih rentang tanggal berurutan di dalam tahun ajaran yang dipilih.'];
            }
            $start = $this->startDate;
            $end = $this->endDate;
        }
        $sessions = app(AttendanceCalculation::class)
            ->reportSessions($year->id, $semester?->id, $start, $end, $this->activityType)
            ->with('activity.semester')->orderBy(config('attendance.verified_scoring') ? 'actual_at' : 'open_at')->orderBy('id')->get();
        $studentQuery = Student::query()->with(['enrollments' => fn ($query) => $query->where('academic_year_id', $year->id)->with('classroom')])
            ->whereHas('enrollments', function ($query) use ($year): void {
                $query->where('academic_year_id', $year->id);
                if ($this->classroomId) {
                    $query->where('classroom_id', $this->classroomId);
                }
            })->when(trim($this->search) !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.trim($this->search).'%')->orWhere('nis', 'like', '%'.trim($this->search).'%')))->orderBy('name')->orderBy('id');
        $groups = $sessions->groupBy(fn ($session) => $session->activity->semester_id ?? 0)->map(fn ($items) => [
            'name' => $items->first()->activity->semester?->name ?? 'Tanpa semester',
            'sessions' => $items,
            'months' => $items->groupBy(fn ($session) => ($session->actual_at ?? $session->open_at)->translatedFormat('F Y')),
        ]);
        $report = compact('groups') + ['sessionCount' => $sessions->count(), 'filterError' => null,
            'periodLabel' => $year->name.' / '.$start.' – '.$end,
            'schoolName' => app(SchoolContext::class)->school()?->name,
        ];
        if (! $export && $offset === null) {
            return $report;
        }

        $total = $export ? 0 : (clone $studentQuery)->count();
        $students = $export ? $studentQuery->get() : $studentQuery->offset($offset)->limit(self::BLOCK_SIZE)->get();
        $participants = AttendanceSessionParticipant::query()->whereIn('attendance_session_id', $sessions->modelKeys())
            ->whereIn('student_id', $students->modelKeys())->get()->groupBy('student_id');
        $attendances = Attendance::query()->withValidParticipant()->whereIn('attendance_session_id', $sessions->modelKeys())
            ->whereIn('student_id', $students->modelKeys())->get()->groupBy('student_id');
        $weights = app(AttendanceWeightService::class)->factors();
        $rows = $students->map(function (Student $student) use ($groups, $participants, $attendances, $weights): array {
            $participating = $participants->get($student->id, collect())->keyBy('attendance_session_id');
            $recorded = $attendances->get($student->id, collect())->keyBy('attendance_session_id');
            $cells = [];
            $summaries = [];
            $total = array_fill_keys(array_keys(self::STATUSES), 0);
            foreach ($groups as $key => $group) {
                $counts = array_fill_keys(array_keys(self::STATUSES), 0);
                foreach ($group['sessions'] as $session) {
                    $status = $participating->has($session->id) ? ($recorded->get($session->id)?->status ?? 'unrecorded') : null;
                    $cells[$session->id] = $status === null ? '-' : (self::STATUSES[$status] ?? '?');
                    if ($status !== null) {
                        $counts[array_key_exists($status, $counts) ? $status : 'unrecorded']++;
                    }
                }
                $summaries[$key] = $this->summarize($counts, $weights);
                foreach ($counts as $status => $count) {
                    $total[$status] += $count;
                }
            }

            return ['student' => $student, 'cells' => $cells, 'summaries' => $summaries, 'total' => $this->summarize($total, $weights)];
        });

        return $report + compact('rows', 'students', 'total');
    }

    #[Renderless]
    public function workspaceRows(int $offset): array
    {
        $this->authorizeReport();
        abort_if($offset < 0 || $offset > 1_000_000, 422);
        $report = $this->reportData(offset: $offset);
        abort_if($report['filterError'], 422);

        return [
            'total' => $report['total'],
            'rows' => $report['rows']->map(function (array $row): array {
                $student = $row['student'];
                $values = ['name' => $student->name, 'classroom' => $student->enrollments->first()?->classroom?->name];
                foreach ($row['cells'] as $sessionId => $mark) {
                    $values['session-'.$sessionId] = $mark;
                }
                foreach (['total' => $row['total']] + $row['summaries'] as $group => $summary) {
                    foreach (self::TOTALS as $field => $label) {
                        $value = $summary[$field];
                        $values['summary-'.$group.'-'.$field] = str_starts_with($label, '%') && $value !== null ? $value.'%' : $value;
                    }
                }

                return ['id' => $student->id, 'values' => $values, 'editable' => []];
            })->all(),
        ];
    }

    private function workspaceColumns(iterable $groups): array
    {
        $columns = [['key' => 'name', 'label' => 'Nama siswa', 'width' => 230], ['key' => 'classroom', 'label' => 'Kelas', 'width' => 110]];
        foreach ($groups as $key => $group) {
            foreach ($group['months'] as $month => $sessions) {
                foreach ($sessions as $session) {
                    $date = $session->actual_at ?? $session->open_at;
                    $columns[] = ['key' => 'session-'.$session->id, 'label' => $date->translatedFormat('d M'),
                        'subtitle' => $date->format('H:i'), 'title' => $group['name'].' · '.$month.' · '.$session->activity->title.' · '.$session->name,
                        'width' => 84, 'align' => 'center'];
                }
            }
            foreach (self::TOTALS as $field => $label) {
                $columns[] = ['key' => 'summary-'.$key.'-'.$field, 'label' => $label, 'subtitle' => $group['name'],
                    'width' => $field === 'unrecorded' ? 118 : 104, 'align' => 'center'];
            }
        }
        foreach (self::TOTALS as $field => $label) {
            $columns[] = ['key' => 'summary-total-'.$field, 'label' => $label, 'subtitle' => 'Total periode',
                'width' => $field === 'unrecorded' ? 118 : 104, 'align' => 'center'];
        }

        return $columns;
    }

    protected function summarize(array $counts, array $weights): array
    {
        return app(AttendanceCalculation::class)->summarize($counts, $weights);
    }

    public function exportExcel(): BinaryFileResponse
    {
        $this->authorizeReport();
        abort_unless(auth()->user()?->can('reports.export'), 403);
        $data = $this->reportData(true);
        abort_if($data['filterError'], 422, $data['filterError'] ?? 'Filter tidak valid.');

        return Excel::download(new ReportViewExport('exports.reports.attendance-detail', $data + ['activityLabel' => self::TYPES[$this->activityType]], 'Absensi Detail'), 'rekap-absensi-detail-'.now()->format('Ymd-His').'.xlsx');
    }

    public function render(): View
    {
        $report = $this->reportData();

        return view('livewire.reports.attendance-detail', $report + [
            'columns' => $this->workspaceColumns($report['groups']),
            'workspaceKey' => hash('sha256', serialize([$this->academicYearId, $this->semesterId, $this->classroomId,
                $this->period, $this->activityType, $this->startDate, $this->endDate, $this->search])),
            'blockSize' => self::BLOCK_SIZE,
            'years' => AcademicYear::query()->orderByDesc('start_date')->get(),
            'semesters' => Semester::query()->where('academic_year_id', $this->academicYearId)->orderBy('semester_number')->get(),
            'classrooms' => Classroom::query()->orderBy('grade')->orderBy('name')->get(),
            'types' => self::TYPES,
        ]);
    }
}
