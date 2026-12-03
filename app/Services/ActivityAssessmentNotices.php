<?php

namespace App\Services;

use App\Jobs\SendActivityAssessmentNotice;
use App\Models\Activity;
use App\Models\ActivityAssessment;
use App\Models\ActivityAssessmentRecap;
use App\Models\ActivityAssessmentTarget;
use App\Models\ActivityJudge;
use App\Models\ReportVerification;
use App\Models\User;
use App\Notifications\ActivityAssessmentNotice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class ActivityAssessmentNotices
{
    private const PUBLICATION_ACTIONS = [
        'activity_assessment.results_published' => 'Hasil form dipublikasikan',
        'activity_assessment.results_hidden' => 'Publikasi hasil form disembunyikan',
        'activity_assessment.recap_published' => 'Rekap gabungan dipublikasikan',
        'activity_assessment.recap_hidden' => 'Publikasi rekap gabungan disembunyikan',
        'activity_assessment.awards_published' => 'Penghargaan dipublikasikan',
        'activity_assessment.awards_hidden' => 'Publikasi penghargaan disembunyikan',
    ];

    public function afterAudit(string $action, ?Model $subject, ?int $auditId = null): void
    {
        if ($subject === null || (! isset(self::PUBLICATION_ACTIONS[$action]) && ! in_array($action, ['activity_judge.invited', 'activity_judge.finalized', 'activity_judge.revoked', 'activity_score.updated',
            'activity_assessment.finalized', 'activity_assessment.reopened', 'activity_assessment.recap_saved'], true))) {
            return;
        }

        $version = isset(self::PUBLICATION_ACTIONS[$action]) ? $auditId
            : ($subject instanceof ActivityAssessmentRecap ? ($subject->snapshot['version'] ?? count($subject->history ?? [])) : null);
        DB::afterCommit(fn () => rescue(static function () use ($action, $subject, $version): void {
            SendActivityAssessmentNotice::dispatch($action, $subject::class, $subject->id, $subject->school_id, $version);
        }));
    }

    public function deliver(string $action, string $subjectType, int $id, ?int $schoolId, ?int $version): void
    {
        if (! in_array($subjectType, [ActivityJudge::class, ActivityAssessmentTarget::class, ActivityAssessmentRecap::class, ActivityAssessment::class], true)) {
            return;
        }
        $subject = $subjectType::query()->where('school_id', $schoolId)->find($id);
        if ($subject === null) {
            return;
        }
        $formId = match (true) {
            $subject instanceof ActivityJudge, $subject instanceof ActivityAssessmentTarget => $subject->activity_assessment_id,
            default => null,
        };
        $form = $subject instanceof ActivityAssessment ? $subject : ($formId ? ActivityAssessment::withoutGlobalScope('school')->find($formId) : null);
        $recap = $subject instanceof ActivityAssessmentRecap ? $subject : null;
        $activity = Activity::withoutGlobalScope('school')->find($form?->activity_id ?? $recap?->activity_id);
        if ($activity === null || $activity->school_id !== ($form?->school_id ?? $recap?->school_id)) {
            return;
        }
        if (isset(self::PUBLICATION_ACTIONS[$action])) {
            $this->send($activity, self::PUBLICATION_ACTIONS[$action].' · '.($form?->title ?? $recap->name), $action.':'.$subject->id.':'.$version, $form?->created_by);

            return;
        }

        $workspace = app(ActivityAssessmentWorkspace::class);
        if ($form && $action === 'activity_judge.invited') {
            $this->send($activity, 'Undangan juri dibuat untuk '.$form->title, 'invited:'.$subject->id, $form->created_by);
        }
        if ($form && $action === 'activity_judge.finalized') {
            $this->send($activity, 'Juri telah menyelesaikan penilaian '.$form->title, 'judge-final:'.$subject->id, $form->created_by);
        }
        if ($form && $action !== 'activity_judge.invited') {
            if ($action === 'activity_score.updated' && $form->targets()->whereNull('assessed_at')->exists()) {
                return;
            }
            $rows = collect($workspace->formRows($form));
            if ($rows->isNotEmpty() && $rows->every(fn (array $row): bool => $row['score'] !== null)) {
                $this->send($activity, 'Hasil form siap dipublikasikan · '.$form->title, 'form-complete:'.$form->id, $form->created_by);
            }
        }
        if ($recap && in_array($action, ['activity_assessment.finalized', 'activity_assessment.reopened'], true)) {
            $reopened = $action === 'activity_assessment.reopened';
            $this->send($activity, ($reopened ? 'Rekap dibuka untuk koreksi · ' : 'Rekap difinalisasi · ').$recap->name, $action.':'.$recap->id.':'.$version);
            $issuerSchoolId = $activity->school_id ?? $activity->organizer_school_id;
            if ($reopened && $issuerSchoolId !== null && ReportVerification::query()->where('school_id', $issuerSchoolId)
                ->where('metadata->assessment_recap->id', $recap->id)->where('registry_status', 'issued')->exists()) {
                $this->send($activity, 'Dokumen terbit perlu ditinjau setelah koreksi '.$recap->name, 'affected:'.$recap->id.':'.$version);
            }

            return;
        }
        if ($action === 'activity_judge.invited') {
            return;
        }
        foreach ($workspace->recaps($activity)->whereNull('snapshot')->cursor() as $draft) {
            if ($form && ! array_key_exists($form->id, $draft->configuration['forms'])) {
                continue;
            }
            try {
                $preview = $workspace->calculate($activity, $draft->configuration, true);
            } catch (ValidationException) {
                continue;
            }
            if ($preview['rows'] !== []) {
                $this->send($activity, 'Rekap siap difinalisasi · '.$draft->name, 'ready:'.$draft->id.':'.count($draft->history ?? []));
            }
        }
    }

    private function send(Activity $activity, string $title, string $key, ?int $creator = null): void
    {
        $ids = collect([$activity->created_by, $creator]);
        $ids = $activity->school_id === null
            ? $ids->concat($activity->delegates()->where('status', 'approved')->pluck('user_id'))
            : $ids->concat($activity->coaches()->withoutGlobalScope('school')->where('coaches.school_id', $activity->school_id)->where('is_active', true)->pluck('coaches.user_id'));
        $previous = getPermissionsTeamId();
        setPermissionsTeamId($activity->school_id);
        try {
            $users = User::query()->whereKey($ids->filter()->unique()->all())->where('is_active', true)
                ->when($activity->school_id !== null, fn ($query) => $query->whereHas('schoolMemberships', fn ($membership) => $membership
                    ->where('school_id', $activity->school_id)->where('is_active', true)->whereNull('left_at')))->get();
            foreach ($users as $user) {
                $allowed = $activity->school_id === null ? app(GlobalActivityAccess::class)->canManage($user, $activity)
                    : $user->can('activity_assessments.view');
                if ($allowed) {
                    $notice = new ActivityAssessmentNotice($title, $activity->school_id);
                    DatabaseNotification::query()->firstOrCreate(
                        ['id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'simpram:assessment:'.$key.':'.$user->id)->toString()],
                        ['type' => ActivityAssessmentNotice::class, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
                            'data' => $notice->toDatabase(), 'read_at' => null],
                    );
                }
            }
        } finally {
            setPermissionsTeamId($previous);
        }
    }
}
