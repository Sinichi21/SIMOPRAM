<?php

namespace App\Livewire\Reports;

use App\Exports\ReportViewExport;
use App\Models\AcademicYear;
use App\Models\AssessmentConfig;
use App\Models\Classroom;
use App\Models\Semester;
use App\Services\AssessmentService;
use App\Services\GradeReportService;
use App\Support\SchoolContext;
use Illuminate\Support\Str;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Grades extends Component
{
    public ?int $academicYearId = null;

    public ?int $semesterId = null;

    public ?int $classroomId = null;

    public string $search = '';

    public ?int $closureId = null;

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

    protected function exportViewData(string $filename): array
    {
        $school = app(SchoolContext::class)->school();
        abort_unless($school, 409, 'Pilih sekolah aktif terlebih dahulu.');
        $data = app(GradeReportService::class)->exportData(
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

                'reportGeneratedAt' => now(),

                'reportSourceLabel' => (
                    $data[
                        'reportSource'
                    ]
                    ?? 'live'
                ) === 'snapshot'
                        ? 'Snapshot Resmi'
                        : 'Data Berjalan',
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

    public function exportExcel(): BinaryFileResponse
    {
        abort_unless(
            auth()
                ->user()
                ->can(
                    'reports.export'
                ),
            403
        );

        $filename = $this->exportFilename('rekap-nilai').'.xlsx';
        $data = $this->exportViewData($filename);

        return Excel::download(
            new ReportViewExport(
                viewName: 'exports.reports.grades',

                viewData: $data,

                sheetTitle: 'Rekap Nilai'
            ),
            $filename
        );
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

        return view(
            'livewire.reports.grades',
            array_merge(
                [
                    'academicYears' => $academicYears,

                    'semesters' => $semesters,

                    'classrooms' => $classrooms,

                    'closures' => $closures,

                    'syncStatus' => $syncStatus,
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
