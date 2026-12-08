<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\Attendance as AttendanceModel;
use App\Models\AttendanceSessionParticipant;
use App\Models\Classroom;
use App\Models\SchoolDocumentSetting;
use App\Models\ScoutGroup;
use App\Models\Semester;
use App\Models\Student;
use App\Services\AttendanceCalculation;
use App\Services\DocumentSignatoryService;
use App\Services\GradeReportService;
use App\Services\ReportVerificationService;
use App\Support\SchoolContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ReportPdfController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | REKAP NILAI PDF
    |--------------------------------------------------------------------------
    */

    public function grades(
        Request $request,
        SchoolContext $schoolContext,
        GradeReportService $gradeReportService,
        ReportVerificationService $reportVerificationService
    ): Response {
        abort_unless(
            $request->user()?->can(
                'reports.export'
            ),
            403
        );

        abort_unless(
            $schoolContext->hasSchool(),
            409,
            'Pilih sekolah aktif terlebih dahulu.'
        );

        /*
        |--------------------------------------------------------------------------
        | Validasi Query Parameter
        |--------------------------------------------------------------------------
        |
        | Controller mendukung dua bentuk nama parameter agar tetap kompatibel
        | dengan link laporan lama maupun link baru:
        |
        | academic_year_id / academic_year
        | semester_id      / semester
        | classroom_id     / classroom
        | closure_id       / closure
        |
        */

        $request->validate([
            'academic_year_id' => [
                'nullable',
                'integer',
            ],

            'academic_year' => [
                'nullable',
                'integer',
            ],

            'semester_id' => [
                'nullable',
                'integer',
            ],

            'semester' => [
                'nullable',
                'integer',
            ],

            'classroom_id' => [
                'nullable',
                'integer',
            ],

            'classroom' => [
                'nullable',
                'integer',
            ],

            'closure_id' => [
                'nullable',
                'integer',
            ],

            'closure' => [
                'nullable',
                'integer',
            ],
        ]);

        $school =
            $schoolContext->school();

        /*
        |--------------------------------------------------------------------------
        | Filter
        |--------------------------------------------------------------------------
        */

        $academicYear =
            $this->resolveAcademicYear(
                $request
            );

        abort_unless(
            $academicYear,
            422,
            'Tahun ajaran belum dipilih.'
        );

        $semester =
            $this->resolveSemester(
                $request,
                $academicYear
            );

        abort_unless(
            $semester,
            422,
            'Semester belum dipilih.'
        );

        $classroom =
            $this->resolveClassroom(
                $request
            );

        $closureId =
            $this->resolveNullableIntegerInput(
                $request,
                'closure_id',
                'closure'
            );

        /*
        |--------------------------------------------------------------------------
        | Sumber Data Rekap Nilai
        |--------------------------------------------------------------------------
        |
        | Semester terbuka:
        |   StudentScore + FinalGrade
        |
        | Semester terkunci / closure dipilih:
        |   SemesterGradeSnapshot
        |
        | Seluruh pemilihan sumber dilakukan oleh GradeReportService.
        |
        */

        $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'paper' => ['nullable', 'in:a4,a3'],
            'hide_nis' => ['sometimes', 'boolean'],
            'hide_classroom' => ['sometimes', 'boolean'],
            'hide_description' => ['sometimes', 'boolean'],
            'hide_weights' => ['sometimes', 'boolean'],
            'hide_signatures' => ['sometimes', 'boolean'],
            'issue' => ['sometimes', 'boolean'],
            'mode' => ['nullable', 'in:draft,final'],
            'scope' => ['nullable', 'in:all,level,grade,classroom,unit,student'],
            'selection' => ['nullable', 'array', 'max:1000'],
            'selection.*' => ['integer', 'min:1'],
        ]);
        $paper = $request->input('paper') ?? 'a4';
        $issue = $request->boolean('issue');
        $mode = $request->input('mode');
        abort_if($issue && $mode === 'draft', 422, 'Dokumen sementara tidak dapat diterbitkan.');
        abort_if($issue && $mode === 'final' && ! $request->isMethod('POST'), 405);
        try {
            $data = $mode ? $gradeReportService->exportScopedData(
                (int) $academicYear->id, (int) $semester->id, $request->input('scope') ?? 'all',
                $request->input('selection') ?? [], $mode === 'final', $classroom?->id, (string) $request->input('search', ''),
            ) : $gradeReportService->exportData(
                (int) $academicYear->id, (int) $semester->id, $classroom?->id, (string) $request->input('search', ''), $closureId,
            );
        } catch (ValidationException $exception) {
            abort(422, $exception->validator->errors()->first());
        }
        abort_if($issue && $mode === 'final' && $data['completeness']->contains('finalized', false),
            422, 'Finalisasi nilai seluruh anggota terpilih sebelum menerbitkan PDF resmi.');

        $request->attributes->set('file-preview.title', 'Rekap Nilai Semester');
        $request->attributes->set('file-preview.permission', 'reports.export');
        $request->attributes->set('file-preview.metadata', array_filter([
            'Sekolah' => $school->name,
            'Tahun ajaran' => $academicYear->name,
            'Semester' => $semester->name,
            'Kelas' => $classroom?->name ?? 'Semua kelas',
            'Cakupan' => $data['scopeLabel'] ?? null,
            'Jumlah anggota' => $data['students']->count(),
            'Pencarian' => $request->input('search'),
            'Kertas' => strtoupper($paper).' landscape',
            'Sumber data' => $data['isOfficialSnapshot'] ? 'Snapshot Resmi v'.$data['selectedClosure']->version : 'Data Berjalan',
        ]));

        /*
        |--------------------------------------------------------------------------
        | Dokumen Sekolah
        |--------------------------------------------------------------------------
        */

        $documentSetting =
            SchoolDocumentSetting::query()
                ->first();
        $showSignatures = $issue || ! $request->boolean('hide_signatures');
        $signatories = $showSignatures ? app(DocumentSignatoryService::class)->forReport(
            $documentSetting, (int) $school->id, ['principal', 'responsible'],
            $issue ? ['principal' => $documentSetting?->principal_name, 'responsible' => null] : [],
        ) : [];

        $scoutGroup =
            ScoutGroup::query()
                ->where('is_active', true)
                ->first();

        /*
        |--------------------------------------------------------------------------
        | Metadata Laporan
        |--------------------------------------------------------------------------
        */

        $reportSource =
            $data[
                'reportSource'
            ]
            ?? 'live';

        $selectedClosure =
            $data[
                'selectedClosure'
            ]
            ?? null;

        $verification = null;
        if (
            $issue && $reportSource === 'snapshot'
            &&
            $selectedClosure
        ) {
            $verification = $reportVerificationService->issue(
                closure: $selectedClosure,
                documentType: 'grades',
                issuedBy: $request->user()?->id
            );

            $verification->forceFill([
                'title' => 'Rekap Nilai Ekstrakurikuler Pramuka',
                'metadata' => [
                    'report_source' => 'snapshot',
                    'academic_year' => $academicYear->name,
                    'semester' => $semester->name,
                    'classroom' => $classroom?->name ?: 'Semua Kelas',
                    'closure_version' => $selectedClosure->version,
                ],
            ])->save();
        } elseif ($issue) {
            $gradeSnapshot = $mode === 'final' ? [
                'factors' => $data['selectedConfig']->items->map(fn ($item): array => [
                    'id' => $item->assessment_factor_id, 'name' => $item->factor?->name, 'weight' => $item->weight,
                ])->values()->all(),
                'members' => $data['students']->map(fn (Student $student): array => [
                    'id' => $student->id,
                    'name' => $student->name,
                    'nis' => $student->nis,
                    'classroom' => $student->enrollments->first()?->classroom?->name,
                    'scores' => $data['scores']->get($student->id, collect())->map->score->all(),
                    ...$data['finalGrades']->get($student->id)->only(['final_score', 'letter_grade', 'description', 'finalized_at']),
                ])->values()->all(),
            ] : null;
            $verification = $reportVerificationService->issueReportDocument(
                schoolId: (int) $school->id,
                documentType: 'grades',
                snapshotChecksum: $reportVerificationService->contentChecksum([
                    'report' => 'grades',
                    'academic_year_id' => $academicYear->id,
                    'semester_id' => $semester->id,
                    'classroom_id' => $classroom?->id,
                    'data' => $data,
                ]),
                title: $mode === 'final' ? 'Rekap Nilai Final Ekstrakurikuler Pramuka' : 'Rekap Nilai Ekstrakurikuler Pramuka (Data Berjalan)',
                metadata: [
                    'report_source' => $mode === 'final' ? 'scoped_final' : 'live',
                    'academic_year' => $academicYear->name,
                    'semester' => $semester->name,
                    'classroom' => $classroom?->name ?: 'Semua Kelas',
                    ...($mode === 'final' ? [
                        'scope' => $data['scopeLabel'],
                        'member_count' => $data['students']->count(),
                        'grade_snapshot' => $gradeSnapshot,
                    ] : []),
                ],
                sourceType: Semester::class,
                sourceId: (int) $semester->id,
                issuedBy: $request->user()?->id
            );
        }

        $verificationUrl = $verification ? $reportVerificationService->publicUrl($verification) : null;
        $verificationQrDataUri = $verification ? $reportVerificationService->qrDataUri($verification) : null;

        $pdfData =
            array_merge(
                $data,
                [
                    'school' => $school,

                    'academicYear' => $academicYear,

                    'semester' => $semester,

                    'classroom' => $classroom,

                    'documentSetting' => $documentSetting,

                    'scoutGroup' => $scoutGroup,

                    'reportGeneratedAt' => $verification
                        ?->issued_at
                        ?? $data['capturedAt'] ?? now(),

                    'reportSourceLabel' => $reportSource
                            === 'snapshot'
                                ? 'Snapshot Resmi'
                                : match ($mode) {
                                    'draft' => 'DRAF / SEMENTARA',
                                    'final' => 'FINAL',
                                    default => 'Data Berjalan',
                                },

                    'paper' => $paper,
                    'showNis' => ! $request->boolean('hide_nis'),
                    'showClassroom' => ! $request->boolean('hide_classroom'),
                    'showDescription' => ! $request->boolean('hide_description'),
                    'showWeights' => ! $request->boolean('hide_weights'),
                    'showSignatures' => $showSignatures,
                    'signatories' => $signatories,
                    'verification' => $verification,

                    'verificationUrl' => $verificationUrl,

                    'verificationQrDataUri' => $verificationQrDataUri,
                ]
            );

        /*
        |--------------------------------------------------------------------------
        | Nama File
        |--------------------------------------------------------------------------
        */

        $versionSuffix =
            $reportSource
                === 'snapshot'
            &&
            $selectedClosure
                ? '-v'
                    .$selectedClosure->version
                : '';

        $filenameTimestamp =
            $verification
                ?->issued_at
                ?->format(
                    'Ymd-His'
                )
            ?? now()->format(
                'Ymd-His'
            );

        $filename =
            ($mode === 'draft' ? 'nilai-sementara-' : ($mode === 'final' ? 'nilai-final-' : 'rekap-nilai-'))
            .Str::slug(
                $school->name
            )
            .($mode ? '-'.Str::slug($academicYear->name).'-'.Str::slug($semester->name) : '')
            .$versionSuffix
            .'-'
            .$filenameTimestamp
            .'.pdf';

        try {
            $pdf = Pdf::loadView('reports.pdf.grades', $pdfData)->setPaper($paper, 'landscape');
            $pdf->render();
            $pdf->getDomPDF()->getCanvas()->page_script(static function (
                int $page, int $pageCount, Canvas $canvas, FontMetrics $fonts
            ) use ($issue): void {
                $font = $fonts->getFont('DejaVu Sans', 'normal');
                $label = "Halaman {$page} dari {$pageCount}";
                $width = $canvas->get_width();
                $height = $canvas->get_height();
                $margin = 10 * 72 / 25.4;
                $footerY = $height - 21;
                $color = [0.24, 0.29, 0.27];
                if (! $issue) {
                    $canvas->line($margin, $footerY - 5, $width - $margin, $footerY - 5, $color, 0.4);
                    $canvas->text($margin, $footerY, 'SIMPRAM | Rekapitulasi Nilai Kepramukaan', $font, 7, $color);
                }
                $canvas->text($width - $margin - $fonts->getTextWidth($label, $font, 7), $footerY, $label, $font, 7, $color);
            });
            $binary = $pdf->output();

            if ($verification) {
                $reportVerificationService->archivePdf(
                    verification: $verification,
                    binary: $binary,
                    filename: $filename,
                    signatoryUserIds: [
                        $signatories['principal']['user_id'] ?? null,
                        $signatories['responsible']['user_id'] ?? null,
                    ]
                );
                $request->attributes->set('file-preview.archive', $verification->code);
            }
        } catch (Throwable $exception) {
            if ($verification) {
                $reportVerificationService->discardFailedIssue($verification);
            }

            throw $exception;
        }

        if ($mode) {
            $gradeReportService->recordScopedExport(
                $data, 'pdf', $request->input('scope') ?? 'all', $request->input('selection') ?? [], $verification?->id,
            );
        }

        return response(
            $binary,
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'
                    .addslashes($filename)
                    .'"',
                'Content-Length' => (string) strlen($binary),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store, max-age=0',
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | REKAP ABSENSI PDF
    |--------------------------------------------------------------------------
    */

    public function attendance(
        Request $request,
        SchoolContext $schoolContext,
        ReportVerificationService $reportVerificationService
    ): Response {
        abort_unless(
            $request->user()?->can(
                'reports.export'
            ),
            403
        );

        abort_unless(
            $schoolContext->hasSchool(),
            409,
            'Pilih sekolah aktif terlebih dahulu.'
        );

        $school =
            $schoolContext->school();

        /*
        |--------------------------------------------------------------------------
        | Filter
        |--------------------------------------------------------------------------
        */

        $academicYear =
            $this->resolveAcademicYear(
                $request
            );

        abort_unless(
            $academicYear,
            422,
            'Tahun ajaran belum dipilih.'
        );

        $semester =
            $this->resolveSemester(
                $request,
                $academicYear
            );

        $classroom =
            $this->resolveClassroom(
                $request
            );

        /*
        |--------------------------------------------------------------------------
        | Session Absensi
        |--------------------------------------------------------------------------
        */

        $period = $semester ?? $academicYear;
        $verified = config('attendance.verified_scoring');
        $sessionIds = app(AttendanceCalculation::class)->reportSessions(
            $academicYear->id, $semester?->id, $verified ? $period->start_date?->toDateString() : null,
            $verified ? $period->end_date?->toDateString() : null, $verified ? 'regular' : 'all',
        )->pluck('id');

        $students =
            Student::query()
                ->when(! $verified, fn ($query) => $query->where('status', 'active'))
                ->whereHas(
                    'enrollments',
                    function ($query) use (
                        $academicYear,
                        $classroom
                    ): void {
                        $query->where(
                            'academic_year_id',
                            $academicYear->id
                        );

                        if ($classroom) {
                            $query->where(
                                'classroom_id',
                                $classroom->id
                            );
                        }
                    }
                )
                ->with([
                    'enrollments' => function ($query) use (
                        $academicYear
                    ): void {
                        $query
                            ->where(
                                'academic_year_id',
                                $academicYear->id
                            )
                            ->with(
                                'classroom'
                            );
                    },
                ])
                ->orderBy(
                    'name'
                )
                ->get();

        $studentIds =
            $students->pluck(
                'id'
            );

        /*
        |--------------------------------------------------------------------------
        | Jumlah sesi yang diikuti masing-masing siswa
        |--------------------------------------------------------------------------
        */

        $participantCounts =
            AttendanceSessionParticipant::query()
                ->whereIn(
                    'attendance_session_id',
                    $sessionIds
                )
                ->whereIn(
                    'student_id',
                    $studentIds
                )
                ->selectRaw(
                    'student_id, COUNT(*) as total'
                )
                ->groupBy(
                    'student_id'
                )
                ->pluck(
                    'total',
                    'student_id'
                );

        /*
        |--------------------------------------------------------------------------
        | Status Absensi
        |--------------------------------------------------------------------------
        */

        $attendanceCounts =
            AttendanceModel::query()->withValidParticipant()
                ->whereIn(
                    'attendance_session_id',
                    $sessionIds
                )
                ->whereIn(
                    'student_id',
                    $studentIds
                )
                ->selectRaw(
                    'student_id, status, COUNT(*) as total'
                )
                ->groupBy(
                    'student_id',
                    'status'
                )
                ->get()
                ->groupBy(
                    'student_id'
                );

        /*
        |--------------------------------------------------------------------------
        | Susun Row Laporan
        |--------------------------------------------------------------------------
        */

        $rows =
            $students
                ->map(
                    function (
                        Student $student
                    ) use (
                        $participantCounts,
                        $attendanceCounts
                    ): array {

                        $participants =
                            (int) (
                                $participantCounts[
                                    $student->id
                                ] ?? 0
                            );

                        $counts =
                            $attendanceCounts
                                ->get(
                                    $student->id,
                                    collect()
                                )
                                ->pluck(
                                    'total',
                                    'status'
                                );

                        $present =
                            (int) (
                                $counts[
                                    'present'
                                ] ?? 0
                            );

                        $late =
                            (int) (
                                $counts[
                                    'late'
                                ] ?? 0
                            );

                        $sick =
                            (int) (
                                $counts[
                                    'sick'
                                ] ?? 0
                            );

                        $excused =
                            (int) (
                                $counts[
                                    'excused'
                                ] ?? 0
                            );

                        $absent =
                            (int) (
                                $counts[
                                    'absent'
                                ] ?? 0
                            );

                        $recorded =
                            $present
                            + $late
                            + $sick
                            + $excused
                            + $absent;

                        $unrecorded =
                            max(
                                0,
                                $participants
                                - $recorded
                            );

                        $presencePercentage = app(AttendanceCalculation::class)->physicalPercentage(
                            $present + $late, $participants, $recorded,
                        ) ?? (config('attendance.verified_scoring') ? null : 0);

                        return [
                            'student' => $student,

                            'participants' => $participants,

                            'present' => $present,

                            'late' => $late,

                            'sick' => $sick,

                            'excused' => $excused,

                            'absent' => $absent,

                            'unrecorded' => $unrecorded,

                            'presence_percentage' => $presencePercentage,
                        ];
                    }
                );

        /*
        |--------------------------------------------------------------------------
        | Generate PDF
        |--------------------------------------------------------------------------
        */

        $documentSetting =
            SchoolDocumentSetting::query()
                ->with('responsibleCoach')
                ->first();

        $scoutGroup =
            ScoutGroup::query()
                ->where('is_active', true)
                ->first();

        $signatories = app(DocumentSignatoryService::class)->forReport(
            $documentSetting, (int) $school->id, ['principal', 'responsible'],
            ['principal' => $documentSetting?->principal_name, 'responsible' => null],
        );
        $verification = $reportVerificationService->issueReportDocument(
            schoolId: (int) $school->id,
            documentType: 'attendance',
            snapshotChecksum: $reportVerificationService->contentChecksum([
                'report' => 'attendance',
                'academic_year_id' => $academicYear->id,
                'semester_id' => $semester?->id,
                'classroom_id' => $classroom?->id,
                'session_ids' => $sessionIds->values()->all(),
                'rows' => $rows,
            ]),
            title: 'Rekap Absensi Ekstrakurikuler Pramuka',
            metadata: [
                'academic_year' => $academicYear->name,
                'semester' => $semester?->name ?: 'Semua Semester',
                'classroom' => $classroom?->name ?: 'Semua Kelas',
                'session_count' => $sessionIds->count(),
            ],
            sourceType: $semester ? Semester::class : AcademicYear::class,
            sourceId: (int) ($semester?->id ?: $academicYear->id),
            issuedBy: $request->user()?->id
        );

        $verificationUrl = $reportVerificationService->publicUrl($verification);
        $verificationQrDataUri = $reportVerificationService->qrDataUri($verification);

        $pdf = Pdf::loadView(
            'reports.pdf.attendance',
            [
                'school' => $school,
                'academicYear' => $academicYear,
                'semester' => $semester,
                'classroom' => $classroom,
                'rows' => $rows,
                'sessionCount' => $sessionIds->count(),
                'signatories' => $signatories,
                'documentSetting' => $documentSetting,
                'scoutGroup' => $scoutGroup,
                'verification' => $verification,
                'verificationUrl' => $verificationUrl,
                'verificationQrDataUri' => $verificationQrDataUri,
            ]
        )->setPaper('a4', 'landscape');

        $filename = 'rekap-absensi-'
            .Str::slug($school->name)
            .'-'
            .$verification->issued_at->format('Ymd-His')
            .'.pdf';

        try {
            $binary = $pdf->output();

            $reportVerificationService->archivePdf(
                verification: $verification,
                binary: $binary,
                filename: $filename,
                signatoryUserIds: [
                    $signatories['principal']['user_id'] ?? null,
                    $signatories['responsible']['user_id'] ?? null,
                ]
            );
        } catch (Throwable $exception) {
            $reportVerificationService->discardFailedIssue($verification);
            throw $exception;
        }

        $request->attributes->set('file-preview.archive', $verification->code);
        $request->attributes->set('file-preview.title', $verification->title);
        $request->attributes->set('file-preview.permission', 'reports.export');

        return response(
            $binary,
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'
                    .addslashes($filename)
                    .'"',
                'Content-Length' => (string) strlen($binary),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store, max-age=0',
            ]
        );

    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Tahun Ajaran
    |--------------------------------------------------------------------------
    */

    protected function resolveAcademicYear(
        Request $request
    ): ?AcademicYear {
        $academicYearId =
            $this->resolveNullableIntegerInput(
                $request,
                'academic_year_id',
                'academic_year'
            );

        if ($academicYearId) {
            return AcademicYear::query()
                ->findOrFail(
                    $academicYearId
                );
        }

        return AcademicYear::query()
            ->where(
                'is_active',
                true
            )
            ->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Semester
    |--------------------------------------------------------------------------
    */

    protected function resolveSemester(
        Request $request,
        AcademicYear $academicYear
    ): ?Semester {
        $semesterId =
            $this->resolveNullableIntegerInput(
                $request,
                'semester_id',
                'semester'
            );

        if ($semesterId) {
            return Semester::query()
                ->where(
                    'academic_year_id',
                    $academicYear->id
                )
                ->findOrFail(
                    $semesterId
                );
        }

        return Semester::query()
            ->where(
                'academic_year_id',
                $academicYear->id
            )
            ->where(
                'is_active',
                true
            )
            ->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Kelas
    |--------------------------------------------------------------------------
    */

    protected function resolveClassroom(
        Request $request
    ): ?Classroom {
        $classroomId =
            $this->resolveNullableIntegerInput(
                $request,
                'classroom_id',
                'classroom'
            );

        if (! $classroomId) {
            return null;
        }

        return Classroom::query()
            ->findOrFail(
                $classroomId
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Integer dari Dua Nama Parameter
    |--------------------------------------------------------------------------
    |
    | Digunakan untuk menjaga kompatibilitas parameter query lama dan baru.
    |
    */

    protected function resolveNullableIntegerInput(
        Request $request,
        string $primaryKey,
        string $fallbackKey
    ): ?int {
        if (
            $request->filled(
                $primaryKey
            )
        ) {
            return (int) $request->input(
                $primaryKey
            );
        }

        if (
            $request->filled(
                $fallbackKey
            )
        ) {
            return (int) $request->input(
                $fallbackKey
            );
        }

        return null;
    }
}
