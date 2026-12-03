<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\ActivityAssessment;
use App\Models\ActivityAssessmentRecap;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PublicAssessmentService
{
    public const DEFAULT_VISIBILITY = ['level' => 'winners', 'limit' => null, 'members' => false];

    public function setPublished(ActivityAssessment $assessment, bool $published, ?array $visibility = null): void
    {
        if ($assessment->school_id === null) {
            app(GlobalActivityAccess::class)->authorize($assessment->activity()->withoutGlobalScope('school')->firstOrFail());
        } else {
            abort_unless(auth()->user()?->can('activity_assessments.publish'), 403);
        }
        abort_unless(app(SchoolContext::class)->id() === $assessment->school_id, 404);

        DB::transaction(function () use ($assessment, $published, $visibility): void {
            $assessment = ActivityAssessment::query()->where('school_id', $assessment->school_id)->lockForUpdate()->findOrFail($assessment->id);
            if ($published && (! $assessment->isPublished() || $this->rankings($assessment)->whereNotNull('score')->isEmpty())) {
                throw ValidationException::withMessages(['publication' => 'Publikasikan form dan lengkapi setidaknya satu hasil penilaian terlebih dahulu. Draft juri tidak dihitung.']);
            }
            $this->writePublication($assessment, 'results_published_at', 'results_published_by', 'public_visibility', 'results', $published, $visibility);
        });
    }

    public function setRecapPublished(Activity $activity, ActivityAssessmentRecap $recap, string $kind, bool $published, ?array $visibility = null): void
    {
        app(ActivityAssessmentWorkspace::class)->activity($activity->id, $activity->school_id === null, 'publish');
        abort_unless(in_array($kind, ['recap', 'awards'], true), 404);
        DB::transaction(function () use ($activity, $recap, $kind, $published, $visibility): void {
            $activity = Activity::query()->where('school_id', $activity->school_id)->lockForUpdate()->findOrFail($activity->id);
            $recap = app(ActivityAssessmentWorkspace::class)->recaps($activity)->lockForUpdate()->findOrFail($recap->id);
            if ($published) {
                app(ActivityAssessmentWorkspace::class)->checkRecapSources($activity, $recap);
            }
            if ($published && (! $activity->is_public || $activity->approval_status !== 'approved'
                || ! in_array($activity->status, ['published', 'ongoing', 'completed'], true) || $recap->snapshot === null
                || ($kind === 'awards' && empty($recap->snapshot['awards'])))) {
                throw ValidationException::withMessages(['publication' => 'Publikasi memerlukan kegiatan publik dan hasil final yang tersedia.']);
            }
            $this->writePublication($recap, $kind === 'recap' ? 'published_at' : 'awards_published_at',
                $kind === 'recap' ? 'results_published_by' : 'awards_published_by',
                $kind === 'recap' ? 'public_visibility' : 'awards_visibility', $kind, $published, $visibility);
        });
    }

    private function writePublication(ActivityAssessment|ActivityAssessmentRecap $model, string $date, string $actor, string $settings, string $event, bool $published, ?array $visibility): void
    {
        if ($visibility !== null) {
            $visibility = $this->validateVisibility($visibility, $event);
        }
        $wasPublished = $model->{$date} !== null && $model->{$date}->lte(now());
        $stateChanged = $published !== $wasPublished || (! $published && $model->{$date} !== null);
        $changes = $stateChanged ? [$date => $published ? now() : null, $actor => $published ? auth()->id() : null] : [];
        if ($visibility !== null && $visibility !== $model->{$settings}) {
            $changes[$settings] = $visibility;
        }
        if ($changes !== []) {
            $model->forceFill($changes)->save();
            app(AssessmentAuditService::class)->record(
                action: 'activity_assessment.'.$event.'_'.($stateChanged ? ($published ? 'published' : 'hidden') : 'visibility_updated'),
                subject: $model, metadata: $visibility, module: 'activity_assessment',
            );
        }
    }

    public function validateVisibility(array $visibility, string $kind): array
    {
        $valid = validator($visibility, [
            'level' => ['required', $kind === 'awards' ? 'in:winners' : ($kind === 'recap' ? 'in:winners,rank,score,forms,criteria' : 'in:winners,rank,score,criteria')],
            'limit' => ['nullable', 'integer', 'min:1'], 'members' => ['required', 'boolean'],
        ])->validate();

        return ['level' => $valid['level'], 'limit' => filled($valid['limit'] ?? null) && $kind !== 'awards' ? (int) $valid['limit'] : null, 'members' => (bool) $valid['members']];
    }

    public function publishedRecaps(Activity $activity, string $kind = 'recap'): Builder
    {
        return ActivityAssessmentRecap::query()->where('school_id', $activity->school_id)->where('activity_id', $activity->id)
            ->whereNotNull('snapshot')->where($kind === 'awards' ? 'awards_published_at' : 'published_at', '<=', now());
    }

    public function recapPresentation(ActivityAssessmentRecap $recap, string $kind = 'recap', ?array $visibility = null): array
    {
        $snapshot = $recap->snapshot ?? [];
        $childForms = collect($snapshot['forms'] ?? [])->filter(fn (array $source): bool => isset($source['activity_id']) && (int) $source['activity_id'] !== (int) $recap->activity_id);
        $grants = $this->childDetailGrants($recap, $childForms);
        $restricted = $childForms->diffKeys($grants)->isNotEmpty();
        if ($childForms->isNotEmpty()) {
            $visibility ??= ($kind === 'awards' ? $recap->awards_visibility : $recap->public_visibility) ?? self::DEFAULT_VISIBILITY;
            $visibility['members'] = $visibility['members'] && ! $restricted && $grants->every(fn (array $grant): bool => $grant['members']);
        }
        if ($kind === 'awards') {
            $visibility ??= $recap->awards_visibility ?? self::DEFAULT_VISIBILITY;

            return ['title' => $recap->name, 'awards' => collect($snapshot['awards'] ?? [])->map(fn (array $award): array => [
                'name' => $award['name'], 'winners' => collect($award['winners'])->map(fn (array $row): array => $this->safeRow($row, $visibility))->all(),
            ])->all()];
        }
        $visibility ??= $recap->public_visibility ?? ['level' => 'score', 'limit' => null, 'members' => false];
        $rows = collect($snapshot['rows'] ?? [])->map(function (array $row) use ($snapshot, $visibility, $childForms, $grants, $restricted): array {
            $details = [];
            if ($restricted) {
                $row['score'] = null;
            }
            if (in_array($visibility['level'], ['forms', 'criteria'], true)) {
                foreach ($snapshot['forms'] ?? [] as $id => $form) {
                    if ($childForms->has($id) && ! $grants->has($id)) {
                        continue;
                    }
                    $details[] = ['name' => $form['title'], 'score' => $row['scores'][$id] ?? null];
                    if ($visibility['level'] === 'criteria' && (! $childForms->has($id) || $grants->get($id)['level'] === 'criteria')) {
                        foreach ($form['criteria'] ?? [] as $criterion => $name) {
                            $details[] = ['name' => $form['title'].' · '.$name, 'score' => $row['criteria'][$id][$criterion] ?? null];
                        }
                    }
                }
            }

            $row['details'] = $details;

            return $row;
        });

        return $this->presentation($recap->name, $rows, $visibility);
    }

    private function childDetailGrants(ActivityAssessmentRecap $recap, Collection $sources): Collection
    {
        if ($sources->isEmpty()) {
            return collect();
        }
        $forms = ActivityAssessment::withoutGlobalScope('school')->where('school_id', $recap->school_id)
            ->whereKey($sources->keys()->all())->where('status', 'published')->where('results_published_at', '<=', now())->get();
        $publicActivities = Activity::withoutGlobalScope('school')->where('school_id', $recap->school_id)
            ->where('parent_activity_id', $recap->activity_id)->whereIn('id', $forms->pluck('activity_id'))
            ->where('is_public', true)->where('approval_status', 'approved')
            ->whereIn('status', ['published', 'ongoing', 'completed'])
            ->where(fn (Builder $query) => $query->whereNull('published_at')->orWhere('published_at', '<=', now()))
            ->pluck('id')->all();

        return $forms->filter(fn (ActivityAssessment $form): bool => in_array($form->activity_id, $publicActivities, true)
            && $form->activity_id === (int) $sources->get($form->id)['activity_id'])
            ->mapWithKeys(fn (ActivityAssessment $form): array => [$form->id => $form->public_visibility ?? ['level' => 'score', 'limit' => null, 'members' => false]])
            ->filter(fn (array $settings): bool => empty($settings['limit']) && in_array($settings['level'], ['score', 'criteria'], true));
    }

    public function formPresentation(ActivityAssessment $assessment, ?array $visibility = null): array
    {
        $visibility ??= $assessment->public_visibility ?? ['level' => 'score', 'limit' => null, 'members' => false];
        $rows = $this->rankings($assessment, includeTarget: true);
        if ($visibility['members'] || $visibility['level'] === 'criteria') {
            $scope = fn ($query) => $query->withoutGlobalScope('school')->where('school_id', $assessment->school_id);
            $assessment->targets->load(['members' => $scope, 'members.student' => $scope, 'scores' => $scope,
                'activityEntry' => fn ($query) => $query->where('activity_id', $assessment->activity_id), 'activityEntry.members']);
        }
        $rows = $rows->map(function (array $row) use ($assessment, $visibility): array {
            $target = $assessment->targets->find($row['target']);
            $members = [];
            if ($visibility['members'] && $assessment->isTeam()) {
                $members = $target->members->pluck('student.name')->filter()->values()->all();
                if ($members === [] && $target->activityEntry?->activity_id === $assessment->activity_id) {
                    $members = $target->activityEntry->members->where('status', 'active')->where('role', 'student')->where('is_reserve', false)->pluck('name')->all();
                }
            }
            $details = [];
            if ($visibility['level'] === 'criteria') {
                $judges = $assessment->judges->whereNotNull('finalized_at')->whereNull('revoked_at');
                foreach ($assessment->criteria as $criterion) {
                    $score = $assessment->is_special
                        ? $judges->map(fn ($judge) => $judge->scores[$target->id][$criterion->id] ?? null)->filter(fn ($score): bool => $score !== null)->avg()
                        : $target->scores->firstWhere('activity_assessment_criterion_id', $criterion->id)?->score;
                    $details[] = ['name' => $criterion->name, 'score' => $score === null ? null : round((float) $score, 2)];
                }
            }

            return $row + ['details' => $details, 'members' => $members];
        });

        return $this->presentation($assessment->title, $rows, $visibility);
    }

    private function presentation(string $title, Collection $rows, array $visibility): array
    {
        $limit = $visibility['level'] === 'winners' ? 1 : $visibility['limit'];
        $rows = $rows->filter(fn (array $row): bool => $row['rank'] !== null && ($limit === null || $row['rank'] <= $limit));

        return ['title' => $title, 'rows' => $rows->map(fn (array $row): array => $this->safeRow($row, $visibility))->values()->all(),
            'show_rank' => $visibility['level'] !== 'winners', 'show_score' => in_array($visibility['level'], ['score', 'forms', 'criteria'], true)];
    }

    private function safeRow(array $row, array $visibility): array
    {
        $safe = ['name' => $row['name']];
        if ($visibility['level'] !== 'winners') {
            $safe['rank'] = $row['rank'];
        }
        if (in_array($visibility['level'], ['score', 'forms', 'criteria'], true)) {
            $safe['score'] = $row['score'];
        }
        if (in_array($visibility['level'], ['forms', 'criteria'], true)) {
            $safe['details'] = $row['details'] ?? [];
        }
        if ($visibility['members']) {
            $safe['members'] = array_values(array_filter(array_map(fn ($member) => is_array($member) ? ($member['name'] ?? null) : $member, $row['members'] ?? [])));
        }

        return $safe;
    }

    /** @return Collection<int, ActivityAssessment> */
    public function publishedFor(Activity $activity): Collection
    {
        return ActivityAssessment::withoutGlobalScope('school')->where('school_id', $activity->school_id)
            ->where('activity_id', $activity->id)->where('status', 'published')
            ->whereNotNull('results_published_at')->where('results_published_at', '<=', now())->orderBy('id')->get();
    }

    /** @return Collection<int, array{name: string, score: ?float, rank: ?int}> */
    public function rankings(ActivityAssessment $assessment, bool $includeTarget = false): Collection
    {
        $scope = fn ($query) => $query->withoutGlobalScope('school')->where('school_id', $assessment->school_id);
        $assessment->load(['targets' => $scope, 'targets.student' => $scope, 'targets.scoutUnit' => $scope, 'criteria' => $scope, 'judges' => $scope]);
        if ($assessment->is_special) {
            return app(ActivityJudgeService::class)->rankings($assessment)->map(fn (array $row): array => [
                'name' => $row['target']->participant_name ?? $row['target']->student?->name ?? $row['target']->scoutUnit?->name ?? 'Peserta',
                'score' => $row['score'], 'rank' => $row['rank'], 'judge_scores' => $row['judge_scores'],
            ] + ($includeTarget ? ['target' => $row['target']->id] : []));
        }
        $previousScore = null;
        $rank = 0;

        return $assessment->targets->sortByDesc(fn ($target) => $target->assessed_at ? $target->normalized_score : -1)->values()
            ->map(function ($target, int $index) use (&$previousScore, &$rank, $includeTarget): array {
                $score = $target->assessed_at ? round($target->normalized_score, 2) : null;
                if ($score !== null && $score !== $previousScore) {
                    $rank = $index + 1;
                }
                $previousScore = $score;

                return ['name' => $target->participant_name ?? $target->student?->name ?? $target->scoutUnit?->name ?? 'Peserta', 'score' => $score, 'rank' => $score === null ? null : $rank]
                    + ($includeTarget ? ['target' => $target->id] : []);
            });
    }
}
