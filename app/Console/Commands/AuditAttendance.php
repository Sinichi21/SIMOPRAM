<?php

namespace App\Console\Commands;

use App\Models\AssessmentConfig;
use App\Models\AttendanceSession;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentScore;
use App\Services\AssessmentService;
use App\Services\AttendanceCalculation;
use App\Services\SemesterClosureService;
use App\Support\SchoolContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('attendance:audit {--school= : ID sekolah} {--year= : ID tahun ajaran} {--semester= : ID semester} {--classroom= : ID kelas} {--student= : ID siswa} {--from= : YYYY-MM-DD} {--to= : YYYY-MM-DD} {--details : Tampilkan ID dan perubahan nilai per baris}')]
#[Description('Audit integritas presensi dan dry-run perbandingan nilai tanpa menulis data')]
class AuditAttendance extends Command
{
    public function handle(SchoolContext $context, AttendanceCalculation $calculation, AssessmentService $assessment): int
    {
        $filters = validator(array_filter($this->options(), fn ($value) => $value !== null), [
            'school' => 'required|integer|min:1',
            'year' => 'sometimes|required|integer|min:1',
            'semester' => 'sometimes|required|integer|min:1',
            'classroom' => 'sometimes|required|integer|min:1',
            'student' => 'sometimes|required|integer|min:1',
            'from' => 'sometimes|required|date_format:Y-m-d',
            'to' => $this->option('from') ? 'sometimes|required|date_format:Y-m-d|after_or_equal:from' : 'sometimes|required|date_format:Y-m-d',
        ]);
        if ($filters->fails()) {
            $this->error($filters->errors()->first());

            return self::INVALID;
        }
        $school = School::query()->find($this->option('school'));
        if (! $school) {
            $this->error('Sekolah tidak ditemukan.');

            return self::INVALID;
        }

        $previous = $context->school();
        $context->set($school);
        try {
            $this->auditSessions();
            $this->compareScores($calculation, $assessment);
        } finally {
            if ($previous) {
                $context->set($previous);
            } else {
                $context->clear();
            }
        }

        return self::SUCCESS;
    }

    private function auditSessions(): void
    {
        $totals = [];
        $now = now();
        $student = $this->option('student');
        $classroom = $this->option('classroom');
        AttendanceSession::query()->with(['participants.student.enrollments', 'attendances', 'activity.academicYear', 'activity.semester'])
            ->whereHas('activity', fn ($query) => $query
                ->when($this->option('year'), fn ($query, $year) => $query->where('academic_year_id', $year))
                ->when($this->option('semester'), fn ($query, $semester) => $query->where('semester_id', $semester)))
            ->when($this->option('from'), fn ($query, $date) => $query->whereRaw('DATE(COALESCE(actual_at, open_at)) >= ?', [$date]))
            ->when($this->option('to'), fn ($query, $date) => $query->whereRaw('DATE(COALESCE(actual_at, open_at)) <= ?', [$date]))
            ->chunkById(100, function ($sessions) use (&$totals, $now, $student, $classroom): void {
                foreach ($sessions as $session) {
                    $year = $session->activity->academic_year_id;
                    $participants = $session->participants->filter(fn ($row) => (! $student || (int) $student === $row->student_id)
                        && (! $classroom || $row->student?->enrollments->contains(fn ($enrollment) => $enrollment->academic_year_id === $year
                            && $enrollment->classroom_id === (int) $classroom)));
                    $marks = $session->attendances->filter(fn ($row) => (! $student || (int) $student === $row->student_id)
                        && (! $classroom || $participants->contains('student_id', $row->student_id)));
                    if (($student || $classroom) && $participants->isEmpty() && $marks->isEmpty()) {
                        continue;
                    }
                    $status = $session->execution_status;
                    $date = ($session->actual_at ?? $session->open_at)?->toDateString();
                    $period = $session->activity->semester ?? $session->activity->academicYear;
                    $issues = [
                        'aktivitas_mendatang_denominator_lama' => (int) ($session->is_active && $session->open_at?->gt($now)
                            && $session->activity->activity_type === 'regular' && $participants->isNotEmpty()),
                        'akses_tutup_dengan_presensi' => (int) (! $session->is_active && $marks->isNotEmpty()),
                        'pelaksanaan_belum_dikonfirmasi_dengan_presensi' => (int) (in_array($status, [null, 'scheduled'], true) && $marks->isNotEmpty()),
                        'presensi_kosong_sesi_terlaksana' => in_array($status, ['completed', 'verified'], true)
                            ? $participants->whereNotIn('student_id', $marks->pluck('student_id'))->count() : 0,
                        'presensi_tanpa_peserta_sah' => $marks->filter(fn ($mark) => $mark->activity_id !== $session->activity_id
                            || ! $participants->contains('student_id', $mark->student_id))->count(),
                        'peserta_tanpa_enrollment' => $participants->filter(fn ($row) => ! $row->student?->enrollments->contains('academic_year_id', $year))->count(),
                        'duplikasi_presensi' => $marks->count() - $marks->unique('student_id')->count(),
                        'duplikasi_peserta' => $participants->count() - $participants->unique('student_id')->count(),
                        'tanggal_di_luar_periode' => (int) ($period && $date && ($date < $period->start_date->toDateString() || $date > $period->end_date->toDateString())),
                    ];
                    foreach ($issues as $issue => $count) {
                        $totals[$issue] = ($totals[$issue] ?? 0) + $count;
                        if ($count && $this->option('details')) {
                            $this->line("sesi={$session->id} temuan={$issue} jumlah={$count}");
                        }
                    }
                }
            });
        $this->line('Integritas sesi '.json_encode($totals, JSON_THROW_ON_ERROR));
    }

    private function compareScores(AttendanceCalculation $calculation, AssessmentService $assessment): void
    {
        $totals = ['scores' => 0, 'changed' => 0, 'unavailable' => 0, 'zero_without_session' => 0, 'stale' => 0, 'manual' => 0, 'locked_changes' => 0];
        $closure = app(SemesterClosureService::class);
        foreach (AssessmentConfig::query()->with('items.factor')
            ->when($this->option('year'), fn ($query, $year) => $query->where('academic_year_id', $year))
            ->when($this->option('semester'), fn ($query, $semester) => $query->where('semester_id', $semester))->lazyById() as $config) {
            $factors = $config->items->filter(fn ($item) => $item->factor->source_type === 'attendance')->pluck('assessment_factor_id');
            if ($factors->isEmpty()) {
                continue;
            }
            $locked = $config->semester_id && $closure->isLocked($config->academic_year_id, $config->semester_id);
            Student::query()->whereHas('enrollments', fn ($query) => $query->where('academic_year_id', $config->academic_year_id)
                ->when($this->option('classroom'), fn ($query, $id) => $query->where('classroom_id', $id)))
                ->when($this->option('student'), fn ($query, $id) => $query->whereKey($id))
                ->chunkById(100, function ($students) use ($config, $factors, $locked, $calculation, $assessment, &$totals): void {
                    $results = $calculation->semester($config, $students->modelKeys());
                    $stored = $config->scores()->whereIn('student_id', $students->modelKeys())->whereIn('assessment_factor_id', $factors)
                        ->get()->keyBy(fn (StudentScore $score): string => $score->student_id.':'.$score->assessment_factor_id);
                    foreach ($students as $student) {
                        $result = $results[$student->id];
                        $legacy = $this->option('details') ? $assessment->legacyAttendanceScore($config, $student) : null;
                        foreach ($factors as $factor) {
                            $score = $stored->get($student->id.':'.$factor);
                            $manual = $score?->source === 'manual';
                            $official = $result['official'];
                            $changed = ! $manual && $score?->score !== $official;
                            $totals['scores']++;
                            $totals['manual'] += (int) $manual;
                            $totals['changed'] += (int) $changed;
                            $totals['locked_changes'] += (int) ($locked && $changed);
                            $totals['unavailable'] += (int) ($official === null);
                            $totals['zero_without_session'] += (int) (! $manual && $score?->score === 0.0 && ! $result['required']);
                            $stale = $score?->source === 'attendance' && ($score->source_version !== $result['weight_version']
                                || $score->attendance_fingerprint !== $result['fingerprint'] || $score->score !== $official);
                            $totals['stale'] += (int) $stale;
                            if ($this->option('details') && ($changed || $manual || $stale)) {
                                $this->line(json_encode([
                                    'config' => $config->id, 'student' => $student->id, 'factor' => $factor, 'stored' => $score?->score,
                                    'legacy' => $legacy, 'provisional' => $result['provisional'], 'official' => $official,
                                    'delta' => $official !== null && $score ? round($official - $score->score, 2) : null,
                                    'manual' => $manual, 'locked' => (bool) $locked, 'stale' => $stale,
                                    'required' => $result['required'], 'verified' => $result['verified'], 'missing' => $result['missing'],
                                    'period_conflicts' => $result['period_conflicts'],
                                ], JSON_THROW_ON_ERROR));
                            }
                        }
                    }
                });
        }
        $this->line('Dry-run nilai satu periode penuh '.json_encode($totals, JSON_THROW_ON_ERROR));
    }
}
