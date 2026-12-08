<?php

namespace App\Livewire\Reports;

use App\Exports\ReportViewExport;
use App\Models\AcademicYear;
use App\Models\AssessmentConfig;
use App\Models\Classroom;
use App\Models\ScoutLevel;
use App\Models\ScoutUnit;
use App\Models\Semester;
use App\Models\Student;
use App\Models\User;
use App\Services\AssessmentService;
use App\Services\GradeReportService;
use App\Support\SchoolContext;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Grades extends Component
{
    use WithPagination;

    public ?int $academicYearId = null;

    public ?int $semesterId = null;

    public ?int $classroomId = null;

    public string $search = '';

    public ?int $closureId = null;

    public bool $showScopedExport = false;

    public string $exportScopeType = 'all';

    public array $exportSelection = [];

    public string $exportMode = 'draft';

    public string $exportSearch = '';

    public string $reopenReason = '';

    public bool $showMonitoring = false;

    public string $monitorGroup = 'classroom';

    public string $monitorSearch = '';

    public string $monitorStatus = 'all';

    public string $monitorSort = 'name';

    public ?int $monitorDetail = null;

    public function updatedMonitorGroup(): void
    {
        $this->monitorDetail = null;
        $this->resetPage('monitorPage');
    }

    public function updatedMonitorSearch(): void
    {
        $this->resetPage('monitorPage');
    }

    public function updatedMonitorStatus(): void
    {
        $this->resetPage('monitorPage');
    }

    public function updatedMonitorSort(): void
    {
        $this->resetPage('monitorPage');
    }

    public function updatedMonitorDetail(): void
    {
        $this->resetPage('monitorPage');
    }

    #[Computed]
    public function monitoring(): array
    {
        abort_unless(auth()->user()?->can('reports.grades.view') && app(SchoolContext::class)->id(), 403);
        if (! $this->academicYearId || ! $this->semesterId) {
            return [];
        }
        $service = app(GradeReportService::class);
        try {
            $data = $service->scopedData($this->academicYearId, $this->semesterId, 'all', []);
        } catch (ValidationException) {
            return [];
        }

        $publishedIds = $service->defaultClosure($this->academicYearId, $this->semesterId)
            ?->snapshots()->pluck('student_id')->flip() ?? collect();
        $data['completeness'] = $data['completeness']->map(fn (array $status, int $studentId): array => [
            ...$status,
            'published' => $publishedIds->has($studentId),
        ]);
        $stats = static function ($status): array {
            $complete = $status->where('complete', true)->count();
            $started = $status->where('started', true)->count();

            return [
                'total' => $status->count(),
                'empty' => $status->count() - $started,
                'inProgress' => $started - $complete,
                'complete' => $complete,
                'finalized' => $status->where('finalized', true)->count(),
                'published' => $status->where('published', true)->count(),
                'percent' => $status->isEmpty() ? 0 : (int) round(100 * $complete / $status->count()),
            ];
        };
        $summary = $stats($data['completeness']);
        $levels = ScoutLevel::query()->pluck('name', 'id');
        if ($this->monitorGroup === 'unit') {
            $semester = $data['selectedConfig']->semester;
            $data['students']->load(['scoutUnitMembers' => fn ($query) => $query
                ->whereHas('scoutUnit', fn ($unit) => $unit->where('academic_year_id', $this->academicYearId))
                ->where(fn ($dates) => $dates->whereNull('joined_at')->orWhere('joined_at', '<=', $semester->end_date))
                ->where(fn ($dates) => $dates->whereNull('left_at')->orWhere('left_at', '>=', $semester->start_date))
                ->latest('joined_at')->latest('id')->with('scoutUnit:id,name')]);
        }
        $groups = $data['students']->groupBy(fn (Student $student): int => match ($this->monitorGroup) {
            'level' => $student->scoutLevelHistories->first()?->scout_level_id ?? 0,
            'grade' => $student->enrollments->first()?->classroom?->grade ?? 0,
            'unit' => $student->scoutUnitMembers->first()?->scout_unit_id ?? 0,
            default => $student->enrollments->first()?->classroom_id ?? 0,
        });
        $rows = $groups->map(function ($students, $id) use ($data, $stats, $levels): array {
            $first = $students->first();
            $name = match ($this->monitorGroup) {
                'level' => $levels->get($id, 'Tanpa golongan'),
                'grade' => $id ? 'Tingkat '.$id : 'Tanpa tingkat',
                'unit' => $first->scoutUnitMembers->first()?->scoutUnit?->name ?? 'Tanpa barung atau regu',
                default => $first->enrollments->first()?->classroom?->name ?? 'Tanpa kelas',
            };

            return ['name' => $name, ...$stats($data['completeness']->only($students->pluck('id')->all()))];
        });
        $rows = match ($this->monitorSort) {
            'progress' => $rows->sortByDesc('percent'),
            'total' => $rows->sortByDesc('total'),
            default => $rows->sortBy('name', SORT_NATURAL),
        };
        $details = $groups->get($this->monitorDetail, collect())
            ->filter(fn (Student $student): bool => Str::contains($student->name, trim($this->monitorSearch), ignoreCase: true))
            ->filter(function (Student $student) use ($data): bool {
                $status = $data['completeness'][$student->id];

                return match ($this->monitorStatus) {
                    'empty' => ! $status['started'],
                    'in-progress' => $status['started'] && ! $status['complete'],
                    'complete' => $status['complete'],
                    'finalized' => $status['finalized'],
                    'published' => $status['published'],
                    default => true,
                };
            })->values();
        $page = $this->getPage('monitorPage');
        $pageStudents = $details->forPage($page, 15);
        $latestScores = $data['scores']->only($pageStudents->pluck('id')->all())->map->sortByDesc('updated_at')->map->first();
        $editorNames = User::query()->whereKey($latestScores->pluck('entered_by')->filter()->unique()->all())->pluck('name', 'id');
        $factors = $data['selectedConfig']->items->mapWithKeys(fn ($item): array => [
            $item->assessment_factor_id => $item->factor?->name ?? 'Komponen '.$item->assessment_factor_id,
        ]);
        $detailRows = $pageStudents
            ->map(function (Student $student) use ($data, $levels, $latestScores, $editorNames, $factors): array {
                $status = $data['completeness'][$student->id];
                $latest = $latestScores->get($student->id);

                return [
                    'id' => $student->id,
                    'name' => $student->name,
                    'classroom' => $student->enrollments->first()?->classroom?->name,
                    'level' => $levels->get($student->scoutLevelHistories->first()?->scout_level_id),
                    'filled' => $factors->except($status['missing']->all())->implode(', '),
                    'missing' => $factors->only($status['missing']->all())->implode(', '),
                    'updated' => $latest?->updated_at?->format('d/m/Y H:i'),
                    'editor' => $editorNames->get($latest?->entered_by),
                    ...$status,
                ];
            })->values();
        $details = new LengthAwarePaginator($detailRows, $details->count(), 15, $page, ['pageName' => 'monitorPage']);

        return compact('summary', 'rows', 'details');
    }

    public function changeMemberFinalization(bool $reopen = false): void
    {
        $permissions = $reopen ? ['semester_closures.manage'] : ['assessments.finalize', 'semester_closures.manage'];
        abort_unless(auth()->user()?->canAny($permissions), 403);
        $this->validate(['academicYearId' => 'required', 'semesterId' => 'required']);
        $count = app(GradeReportService::class)->changeFinalization(
            $this->academicYearId, $this->semesterId, $this->exportScopeType, $this->exportSelection,
            $reopen ? $this->reopenReason : null,
        );
        $this->reopenReason = '';
        unset($this->scopedSummary);
        session()->flash('grade-export-status', $reopen ? "Nilai {$count} anggota dibuka kembali." : "Nilai {$count} anggota difinalisasi.");
    }

    public function updatedExportScopeType(): void
    {
        $this->exportSelection = [];
        $this->exportSearch = '';
    }

    #[Computed]
    public function scopedOptions(): array
    {
        abort_unless(auth()->user()?->can('reports.export') && app(SchoolContext::class)->id(), 403);
        $classes = Classroom::query()->whereHas('enrollments', fn ($query) => $query->where('academic_year_id', $this->academicYearId));

        return match ($this->exportScopeType) {
            'classroom' => $classes->orderBy('name')->pluck('name', 'id')->all(),
            'grade' => $classes->distinct()->orderBy('grade')->pluck('grade')->mapWithKeys(fn ($grade) => [$grade => 'Tingkat '.$grade])->all(),
            'level' => ScoutLevel::query()->orderBy('sort_order')->pluck('name', 'id')->all(),
            'unit' => ScoutUnit::query()->where('academic_year_id', $this->academicYearId)->orderBy('name')->pluck('name', 'id')->all(),
            'student' => Student::query()
                ->whereHas('enrollments', fn ($query) => $query->where('academic_year_id', $this->academicYearId))
                ->where(fn ($query) => $query->whereIn('id', $this->exportSelection)
                    ->orWhere('name', 'like', '%'.trim($this->exportSearch).'%'))
                ->orderBy('name')->pluck('name', 'id')->all(),
            default => [],
        };
    }

    #[Computed]
    public function scopedSummary(): array
    {
        abort_unless(auth()->user()?->can('reports.export') && app(SchoolContext::class)->id(), 403);
        if (! $this->academicYearId || ! $this->semesterId) {
            return ['total' => 0, 'complete' => 0, 'attendanceCurrent' => true];
        }

        $service = app(GradeReportService::class);
        try {
            $data = $service->scopedData(
                $this->academicYearId, $this->semesterId, $this->exportScopeType, $this->exportSelection
            );
        } catch (ValidationException) {
            return ['total' => 0, 'complete' => 0, 'attendanceCurrent' => true];
        }
        $rows = $data['completeness'];
        $complete = $rows->where('complete', true)->count();
        $checkAttendance = $this->exportMode === 'final' && $rows->isNotEmpty() && $complete === $rows->count();

        return [
            'total' => $rows->count(),
            'complete' => $complete,
            'finalized' => $rows->where('finalized', true)->count(),
            'attendanceCurrent' => ! $checkAttendance || $service->scopedAttendanceIsCurrent($data),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Mount
    |--------------------------------------------------------------------------
    */

    public function mount(): void
    {
        $year =
            AcademicYear::query()
                ->where(
                    'is_active',
                    true
                )
                ->first();

        $this->academicYearId =
            $year?->id;

        if (! $this->academicYearId) {
            return;
        }

        $semester =
            Semester::query()
                ->where(
                    'academic_year_id',
                    $this->academicYearId
                )
                ->where(
                    'is_active',
                    true
                )
                ->first();

        $this->semesterId =
            $semester?->id;

        $this->selectDefaultReportSource();
    }

    /*
    |--------------------------------------------------------------------------
    | Tahun Ajaran Berubah
    |--------------------------------------------------------------------------
    */

    public function updatedAcademicYearId(): void
    {
        $this->semesterId =
            null;

        $this->classroomId =
            null;

        $this->closureId =
            null;

        if (! $this->academicYearId) {
            return;
        }

        $semester =
            Semester::query()
                ->where(
                    'academic_year_id',
                    $this->academicYearId
                )
                ->where(
                    'is_active',
                    true
                )
                ->first();

        $this->semesterId =
            $semester?->id;

        $this->selectDefaultReportSource();
    }

    /*
    |--------------------------------------------------------------------------
    | Data Laporan
    |--------------------------------------------------------------------------
    */

    protected function getReportData(): array
    {
        return app(
            GradeReportService::class
        )->getData(
            academicYearId: $this->academicYearId,

            semesterId: $this->semesterId,

            classroomId: $this->classroomId,

            search: $this->search,

            closureId: $this->closureId
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Status Sinkronisasi
    |--------------------------------------------------------------------------
    */

    protected function getSyncStatus(
        ?AssessmentConfig $selectedConfig
    ): ?array {
        if (! $selectedConfig) {
            return null;
        }

        $assessmentService =
            app(
                AssessmentService::class
            );

        return [
            'attendance' => $assessmentService
                ->attendanceSyncStatus(
                    $selectedConfig
                ),

            'final' => $assessmentService
                ->finalGradeSyncStatus(
                    $selectedConfig
                ),
        ];
    }

    public function exportCsv(): StreamedResponse
    {
        abort_unless(auth()->user()?->can('reports.export'), 403);

        $filename = $this->exportFilename('rekap-nilai').'.csv';
        $data = $this->exportViewData($filename);

        return response()->streamDownload(function () use ($data): void {
            $handle = fopen('php://output', 'wb');
            fwrite($handle, "\xEF\xBB\xBF");

            try {
                $write = static fn (array $row) => fputcsv($handle, $row, separator: ';', escape: '');
                $write(['Sumber Data', $data['reportSourceLabel']]);
                if ($closure = $data['selectedClosure']) {
                    $write(['Versi Snapshot', 'v'.$closure->version]);
                    $write(['Dikunci Pada', $closure->locked_at?->format('d/m/Y H:i:s')]);
                    $write(['Snapshot Checksum', $closure->snapshot_checksum]);
                }
                $write([]);
                $items = $data['selectedConfig']->items;
                $write(['NIS', 'Nama Siswa', 'Kelas', ...$items->map(fn ($item): string => $this->csvText(
                    ($item->factor?->name ?? 'Faktor '.$item->assessment_factor_id).' ('.number_format((float) $item->weight, 2).'%)'
                )), 'Nilai Akhir', 'Predikat', 'Deskripsi']);

                foreach ($data['students'] as $student) {
                    $scores = $data['scores']->get($student->id, collect());
                    $final = $data['finalGrades']->get($student->id);
                    $nis = (string) $student->nis;
                    $write([
                        preg_match('/^0[0-9]+$/D', $nis) ? "'".$nis : $this->csvText($nis),
                        $this->csvText($student->name),
                        $this->csvText($student->enrollments->first()?->classroom?->name ?? '-'),
                        ...$items->map(fn ($item): string => $this->csvScore($scores->get($item->assessment_factor_id)?->score)),
                        $this->csvScore($final?->final_score),
                        $this->csvText($final?->letter_grade),
                        $this->csvText($final?->description),
                    ]);
                }
            } finally {
                fclose($handle);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function csvText(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^(?:[\s\p{Z}]*[=+\-@]|[\t\r\n])/u', $value) === 1 ? "'".$value : $value;
    }

    private function csvScore(mixed $value): string
    {
        return $value === null ? '' : number_format((float) $value, 2, '.', '');
    }

    /*
    |--------------------------------------------------------------------------
    | Data Export
    |--------------------------------------------------------------------------
    */

    protected function exportViewData(string $filename, bool $scoped = false): array
    {
        $school = app(SchoolContext::class)->school();
        abort_unless($school, 409, 'Pilih sekolah aktif terlebih dahulu.');
        $service = app(GradeReportService::class);
        if ($scoped) {
            $this->validate(['exportMode' => 'required|in:draft,final', 'academicYearId' => 'required', 'semesterId' => 'required']);
        }
        $data = $scoped ? $service->exportScopedData(
            $this->academicYearId, $this->semesterId, $this->exportScopeType, $this->exportSelection, $this->exportMode === 'final'
        ) : $service->exportData(
            $this->academicYearId, $this->semesterId, $this->classroomId, $this->search, $this->closureId
        );
        $metadata = array_filter([
            'Sekolah' => $school->name,
            'Tahun ajaran' => $data['selectedConfig']->academicYear?->name,
            'Semester' => $data['selectedConfig']->semester?->name,
            'Kelas' => $this->classroomId ? Classroom::query()->find($this->classroomId)?->name : 'Semua kelas',
            'Pencarian' => $this->search,
            'Sumber data' => $data['isOfficialSnapshot'] ? 'Snapshot Resmi v'.$data['selectedClosure']->version : 'Data Berjalan',
        ], fn ($value): bool => filled($value));
        $exports = request()->attributes->get('file-preview.exports', []);
        $exports[$filename] = ['title' => 'Rekap Nilai Semester', 'metadata' => $metadata, 'permission' => 'reports.export'];
        request()->attributes->set('file-preview.exports', $exports);

        return array_merge(
            $data,
            [
                'school' => $school,

                'academicYear' => $this->academicYearId
                        ? AcademicYear::query()
                            ->find(
                                $this->academicYearId
                            )
                        : null,

                'semester' => $this->semesterId
                        ? Semester::query()
                            ->find(
                                $this->semesterId
                            )
                        : null,

                'classroom' => $this->classroomId
                        ? Classroom::query()
                            ->find(
                                $this->classroomId
                            )
                        : null,

                'reportGeneratedAt' => $data['capturedAt'] ?? now(),

                'reportSourceLabel' => (
                    $data[
                        'reportSource'
                    ]
                    ?? 'live'
                ) === 'snapshot'
                        ? 'Snapshot Resmi'
                        : match ($data['exportMode'] ?? null) {
                            'draft' => 'DRAF / SEMENTARA',
                            'final' => 'FINAL',
                            default => 'Data Berjalan',
                        },
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Nama File Export
    |--------------------------------------------------------------------------
    */

    protected function exportFilename(
        string $prefix
    ): string {
        $school =
            app(
                SchoolContext::class
            )->school();

        return implode(
            '-',
            array_filter([
                $prefix,

                Str::slug(
                    $school?->name
                    ?? 'sekolah'
                ),

                now()->format(
                    'Ymd-His'
                ),
            ])
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    */

    public function exportExcel(bool $scoped = false): BinaryFileResponse
    {
        abort_unless(
            auth()
                ->user()
                ->can(
                    'reports.export'
                ),
            403
        );

        $prefix = $scoped ? ($this->exportMode === 'final' ? 'nilai-final' : 'nilai-sementara') : 'rekap-nilai';
        $filename = $this->exportFilename($prefix).'.xlsx';
        $data = $this->exportViewData($filename, $scoped);

        $response = Excel::download(
            new ReportViewExport(
                viewName: 'exports.reports.grades',

                viewData: $data,

                sheetTitle: 'Rekap Nilai'
            ),
            $filename
        );
        if ($scoped) {
            app(GradeReportService::class)->recordScopedExport($data, 'xlsx', $this->exportScopeType, $this->exportSelection);
        }

        return $response;
    }

    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        /*
        |--------------------------------------------------------------------------
        | Tahun Ajaran
        |--------------------------------------------------------------------------
        */

        $academicYears =
            AcademicYear::query()
                ->orderByDesc(
                    'start_date'
                )
                ->get();

        /*
        |--------------------------------------------------------------------------
        | Semester
        |--------------------------------------------------------------------------
        */

        $semesters =
            Semester::query()
                ->when(
                    $this->academicYearId,
                    fn ($query) => $query->where(
                        'academic_year_id',
                        $this->academicYearId
                    )
                )
                ->orderBy(
                    'semester_number'
                )
                ->get();

        /*
        |--------------------------------------------------------------------------
        | Kelas
        |--------------------------------------------------------------------------
        */

        $classrooms =
            Classroom::query()
                ->orderBy(
                    'name'
                )
                ->get();

        /*
        |--------------------------------------------------------------------------
        | Laporan
        |--------------------------------------------------------------------------
        */

        $data =
            $this->getReportData();

        /*
        |--------------------------------------------------------------------------
        | Status Sinkronisasi
        |--------------------------------------------------------------------------
        */

        $syncStatus =
            (
                $data[
                    'reportSource'
                ]
                ?? 'live'
            ) === 'live'
                ? $this->getSyncStatus(
                    $data[
                        'selectedConfig'
                    ]
                )
                : null;

        /*
        |--------------------------------------------------------------------------
        | View
        |--------------------------------------------------------------------------
        */

        $closures =
            app(
                GradeReportService::class
            )
                ->closures(
                    $this->academicYearId,
                    $this->semesterId
                );

        $monitor = $this->showMonitoring && auth()->user()?->can('reports.grades.view') ? $this->monitoring : [];
        $summary = $this->showScopedExport && auth()->user()?->can('reports.export')
            ? $this->scopedSummary : ['total' => 0, 'complete' => 0, 'finalized' => 0];
        $canExport = $summary['total'] > 0 && ($this->exportMode !== 'final'
            || ($summary['complete'] === $summary['total'] && $summary['attendanceCurrent']));

        return view(
            'livewire.reports.grades',
            array_merge(
                [
                    'academicYears' => $academicYears,

                    'semesters' => $semesters,

                    'classrooms' => $classrooms,

                    'closures' => $closures,

                    'syncStatus' => $syncStatus,
                    'monitor' => $monitor,
                    'summary' => $summary,
                    'canExport' => $canExport,
                ],
                $data
            )
        );
    }

    public function updatedSemesterId(): void
    {
        $this->classroomId =
            null;

        $this->closureId =
            null;

        $this->selectDefaultReportSource();
    }

    protected function selectDefaultReportSource(): void
    {
        if (
            ! $this->academicYearId
            ||
            ! $this->semesterId
        ) {
            $this->closureId =
                null;

            return;
        }

        $closure =
            app(
                GradeReportService::class
            )
                ->defaultClosure(
                    $this->academicYearId,
                    $this->semesterId
                );

        $this->closureId =
            $closure?->id;
    }
}
