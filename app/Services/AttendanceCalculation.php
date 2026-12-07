<?php

namespace App\Services;

use App\Models\AssessmentConfig;
use App\Models\AttendanceScoreSetting;
use App\Models\AttendanceSession;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;

class AttendanceCalculation
{
    public function __construct(private AttendanceWeightService $weights) {}

    /** @return Builder<AttendanceSession> */
    public function reportSessions(int $year, ?int $semester, ?string $start, ?string $end, string $type): Builder
    {
        $verifiedPolicy = config('attendance.verified_scoring');

        return AttendanceSession::query()
            ->when($verifiedPolicy, fn ($query) => $query->whereIn('execution_status', ['completed', 'verified'])
                ->where('actual_at', '<=', now()), fn ($query) => $query->active())
            ->when($start && $end, fn ($query) => $query->whereBetween($verifiedPolicy ? 'actual_at' : 'open_at',
                [$start.' 00:00:00', $end.' 23:59:59']))
            ->whereHas('activity', fn ($query) => $query->where('academic_year_id', $year)
                ->when($verifiedPolicy, fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->when($semester, fn ($query) => $query->where('semester_id', $semester))
                ->when($type !== 'all', fn ($query) => $query->where('activity_type', $type === 'special' ? '!=' : '=', $type === 'special' ? 'regular' : $type)));
    }

    public function summarize(array $counts, array $weights): array
    {
        $required = array_sum($counts);
        $recorded = $required - ($counts['unrecorded'] ?? 0);
        $denominator = config('attendance.verified_scoring') ? $recorded : $required;
        $points = 0;
        foreach ($counts as $status => $count) {
            $points += $count * ($weights[$status] ?? 0);
        }

        return $counts + [
            'participants' => $required, 'recorded' => $recorded,
            'percentage' => $this->physicalPercentage($counts['present'] + $counts['late'], $required, $recorded),
            'weighted' => $denominator ? round($points * 100 / $denominator, 2) : null,
            'completeness' => $required ? round($recorded * 100 / $required, 2) : null,
        ];
    }

    public function physicalPercentage(int $present, int $required, int $recorded): ?float
    {
        $denominator = config('attendance.verified_scoring') ? $recorded : $required;

        return $denominator ? round($present * 100 / $denominator, 2) : null;
    }

    /** @param list<int> $studentIds */
    public function semester(AssessmentConfig $config, array $studentIds, bool $details = false): array
    {
        abort_unless(app(SchoolContext::class)->id() === (int) $config->school_id, 403);
        $config->loadMissing(['academicYear', 'semester']);
        $scope = fn ($query) => $query->whereIn('student_id', $studentIds);
        $sessionScope = AttendanceSession::query()
            ->where('school_id', $config->school_id)
            ->whereHas('activity', fn ($query) => $query->where('activity_type', 'regular')
                ->where('academic_year_id', $config->academic_year_id)
                ->when($config->semester_id, fn ($query) => $query->where('semester_id', $config->semester_id)));
        $sessionCount = (clone $sessionScope)->count();
        $sessions = $sessionScope
            ->withWhereHas('participants', $scope)->with(['attendances' => $scope, 'activity:id,title,status'])
            ->orderBy('id')->get();
        $setting = $this->weights->setting();
        $weights = array_map(fn ($weight): float => $weight / 100, $setting?->percentages() ?? AttendanceScoreSetting::defaultWeights());
        $result = [];
        foreach ($studentIds as $id) {
            $result[$id] = [
                'scheduled' => 0, 'conducted' => 0, 'verified' => 0, 'cancelled' => 0, 'not_participant' => $sessionCount,
                'required' => 0, 'recorded' => 0, 'missing' => 0, 'period_conflicts' => 0, 'points' => 0.0,
                'statuses' => array_fill_keys(array_keys($weights), 0), 'sessions' => [], 'evidence' => [],
            ];
        }
        $periods = collect([$config->academicYear, $config->semester])->filter();
        $now = now();
        foreach ($sessions as $session) {
            $attendance = $session->attendances->where('activity_id', $session->activity_id)->keyBy('student_id');
            $status = $session->activity->status === 'cancelled' ? 'cancelled' : ($session->execution_status ?? 'scheduled');
            $actual = $session->actual_at?->toDateString();
            $conducted = in_array($status, ['completed', 'verified'], true) && $session->actual_at?->lte($now);
            $inPeriod = $actual && $periods->every(fn ($period) => $actual >= $period->start_date->toDateString()
                && $actual <= $period->end_date->toDateString());
            foreach ($session->participants as $participant) {
                $record = $attendance->get($participant->student_id);
                $mark = $record?->status;
                $row = &$result[$participant->student_id];
                $row['not_participant']--;
                $row['scheduled'] += (int) ($status === 'scheduled');
                $row['conducted'] += (int) $conducted;
                $row['cancelled'] += (int) ($status === 'cancelled');
                $reason = match (true) {
                    $status === 'cancelled' => 'Dibatalkan',
                    ! $conducted => 'Pelaksanaan belum dikonfirmasi',
                    ! $inPeriod => 'Tanggal aktual di luar periode akademik',
                    $status !== 'verified' => 'Belum diverifikasi',
                    ! isset($weights[$mark]) => 'Presensi belum tercatat',
                    default => null,
                };
                $row['period_conflicts'] += (int) ($conducted && ! $inPeriod);
                if ($conducted && $inPeriod) {
                    $row['required']++;
                    $row['verified'] += (int) ($status === 'verified');
                    if (isset($weights[$mark])) {
                        $row['recorded']++;
                        $row['statuses'][$mark]++;
                        $row['points'] += $weights[$mark] * 100;
                    } else {
                        $row['missing']++;
                    }
                }
                $row['evidence'][] = [$session->id, $status, $session->open_at?->toDateTimeString(),
                    $session->actual_at?->toDateTimeString(), $conducted, $inPeriod, $record?->id, $mark, $record?->source];
                if ($details) {
                    $row['sessions'][] = [
                        'id' => $session->id, 'activity' => $session->activity->title,
                        'planned' => ($session->planned_at ?? $session->open_at)?->toDateTimeString(),
                        'actual' => $session->actual_at?->toDateTimeString(), 'execution' => $status,
                        'status' => $mark, 'source' => $record?->source, 'reason' => $reason,
                        'points' => $conducted && $inPeriod && isset($weights[$mark]) ? $weights[$mark] * 100 : null,
                    ];
                }
                unset($row);
            }
        }
        $version = $setting?->version ?? 1;
        foreach ($result as &$row) {
            $required = $row['required'];
            $recorded = $row['recorded'];
            $row['physical_percentage'] = $recorded ? round(($row['statuses']['present'] + $row['statuses']['late']) * 100 / $recorded, 2) : null;
            $row['completeness'] = $required ? round($recorded * 100 / $required, 2) : null;
            $row['provisional'] = $recorded ? round($row['points'] / $recorded, 2) : null;
            $row['official'] = $required && $recorded === $required && $row['verified'] === $required && ! $row['period_conflicts']
                ? $row['provisional'] : null;
            $row['weight_version'] = $version;
            $row['weights'] = $weights;
            $row['fingerprint'] = hash('sha256', json_encode($row['evidence'], JSON_THROW_ON_ERROR));
            unset($row['evidence']);
        }
        unset($row);

        return $result;
    }
}
