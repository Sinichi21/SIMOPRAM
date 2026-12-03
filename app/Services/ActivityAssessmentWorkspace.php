<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\ActivityAssessment;
use App\Models\ActivityAssessmentRecap;
use App\Models\ActivityAssessmentTarget;
use App\Models\Student;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ActivityAssessmentWorkspace
{
    public function activity(int $id, bool $global, string $permission = 'view'): Activity
    {
        $user = auth()->user();
        abort_unless($user?->is_active, 403);
        if ($global) {
            abort_unless(app(SchoolContext::class)->id() === null, 404);

            return app(GlobalActivityAccess::class)->available($user)->findOrFail($id);
        }

        abort_unless($user->can('activity_assessments.'.$permission), 403);
        $schoolId = app(SchoolContext::class)->id();
        abort_if($schoolId === null, 404);

        $assignments = app(ActivityAssignmentFilter::class);

        return $assignments->apply(Activity::query()->where('school_id', $schoolId), $user, $schoolId, $assignments->defaultMode($user), null)->findOrFail($id);
    }

    public function forms(Activity $activity): Builder
    {
        return ActivityAssessment::query()->where('activity_id', $activity->id)->where('school_id', $activity->school_id);
    }

    public function sourceForms(Activity $activity): Builder
    {
        $ids = app(ActivityHierarchyService::class)->accessibleChildren($activity, auth()->user())->modelKeys();

        return ActivityAssessment::query()->where('school_id', $activity->school_id)->whereIn('activity_id', [$activity->id, ...$ids]);
    }

    public function checkRecapSources(Activity $activity, ActivityAssessmentRecap $recap): void
    {
        $sources = collect($recap->snapshot['forms'] ?? [])->pluck('activity_id')->filter()->unique()->diff([$activity->id])->values()->all();
        app(ActivityHierarchyService::class)->authorizeSources($activity, $sources);
    }

    public function recaps(Activity $activity): Builder
    {
        return ActivityAssessmentRecap::query()->where('activity_id', $activity->id)->where('school_id', $activity->school_id);
    }

    public function issuanceRecap(int $id, int $schoolId, bool $lock = false): ActivityAssessmentRecap
    {
        $recap = ActivityAssessmentRecap::query()->where(fn (Builder $query): Builder => $query->where('school_id', $schoolId)->orWhereNull('school_id'))
            ->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())->findOrFail($id);
        if ($recap->school_id !== null) {
            $activity = $this->activity($recap->activity_id, false);
        } else {
            $activity = Activity::withoutGlobalScope('school')->whereNull('school_id')->where('organizer_school_id', $schoolId)
                ->where('approval_status', 'approved')->findOrFail($recap->activity_id);
            app(GlobalActivityAccess::class)->authorize($activity);
        }
        $this->checkRecapSources($activity, $recap);

        return $recap;
    }

    public function duplicate(Activity $activity, int $id, string $title, bool $information, bool $criteria, bool $participants): ActivityAssessment
    {
        $this->activity($activity->id, $activity->school_id === null, 'create');

        return DB::transaction(function () use ($activity, $id, $title, $information, $criteria, $participants): ActivityAssessment {
            $source = $this->forms($activity)->lockForUpdate()->findOrFail($id);
            $copy = new ActivityAssessment([
                'activity_id' => $activity->id, 'title' => $title, 'status' => 'draft',
                'mode' => $source->mode, 'is_special' => $source->is_special,
                'created_by' => auth()->id(), 'description' => $information ? $source->description : null,
                'assessment_factor_id' => $information ? $source->assessment_factor_id : null,
            ]);
            $copy->school_id = $activity->school_id;
            $copy->save();
            if ($criteria) {
                foreach ($source->criteria as $criterion) {
                    $copy->criteria()->create($criterion->only(['name', 'description', 'max_score', 'weight', 'sort_order']));
                }
            }
            if ($participants) {
                $this->copyRoster($source, $copy);
            }
            $this->audit($copy, 'duplicated', ['source_id' => $source->id]);

            return $copy;
        });
    }

    public function copyParticipants(Activity $activity, int $sourceId, int $destinationId): void
    {
        $this->activity($activity->id, $activity->school_id === null, 'update');
        DB::transaction(function () use ($activity, $sourceId, $destinationId): void {
            $forms = $this->forms($activity)->whereKey([$sourceId, $destinationId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $forms->get($sourceId);
            $destination = $forms->get($destinationId);
            abort_unless($source && $destination, 404);
            $this->ensure($sourceId !== $destinationId && $source->mode === $destination->mode && $destination->status === 'draft'
                && ! $destination->archived_at && ! $destination->judges()->exists(), 'Pilih form draft dengan mode yang sama dan tanpa penugasan juri.');
            $this->copyRoster($source, $destination);
            $this->audit($destination, 'participants_copied', ['source_id' => $sourceId]);
        });
    }

    private function copyRoster(ActivityAssessment $source, ActivityAssessment $destination): void
    {
        $keys = $destination->targets->map(fn (ActivityAssessmentTarget $target): string => $this->identity($target))->flip();
        foreach ($source->targets()->with('members')->get() as $target) {
            $key = $this->identity($target);
            if ($keys->has($key)) {
                continue;
            }
            $copy = $destination->targets()->make($target->only(['student_id', 'scout_unit_id', 'participant_name']));
            $copy->activity_entry_id = $target->activity_entry_id;
            $copy->participant_source_id = $target->participant_source_id ?: $target->id;
            $copy->save();
            foreach ($target->members as $member) {
                $copy->members()->create(['student_id' => $member->student_id]);
            }
            $keys->put($key, true);
        }
    }

    public function registeredEntries(Activity $activity, ActivityAssessment $form): Builder
    {
        return $activity->entries()->getQuery()->where('status', 'active')->where('validation_status', 'validated')
            ->where('category', $form->isTeam() ? '!=' : '=', 'individual');
    }

    public function importParticipants(Activity $activity, int $id, array $entryIds = []): void
    {
        $this->activity($activity->id, $activity->school_id === null, 'update');
        DB::transaction(function () use ($activity, $id, $entryIds): void {
            $form = $this->forms($activity)->lockForUpdate()->findOrFail($id);
            $this->ensure($form->is_special && $form->status === 'draft' && ! $form->archived_at && ! $form->judges()->exists(),
                'Impor pendaftaran tersedia untuk form khusus draft tanpa penugasan juri.');
            $entries = $this->registeredEntries($activity, $form)->when($entryIds !== [], fn (Builder $query): Builder => $query->whereKey($entryIds))
                ->with(['members' => fn ($query) => $query
                    ->where('status', 'active')->where('role', 'student')->where('is_reserve', false)])->get();
            $this->ensure($entries->isNotEmpty() && ($entryIds === [] || $entries->count() === count($entryIds)), 'Pilih pendaftaran tervalidasi dari kegiatan dan mode form ini.');
            $students = $activity->school_id === null ? collect() : Student::query()->where('school_id', $activity->school_id)
                ->whereKey($entries->pluck('members')->flatten()->pluck('student_id')->filter()->all())->get()->keyBy('id');
            $targets = $form->targets()->get();
            foreach ($entries as $entry) {
                $studentId = $form->isIndividual() ? $students->get($entry->members->first()?->student_id)?->id : null;
                if ($targets->contains('activity_entry_id', $entry->id) || ($studentId && $targets->contains('student_id', $studentId))) {
                    continue;
                }
                $target = $form->targets()->make(['participant_name' => $entry->name, 'student_id' => $studentId]);
                $target->activity_entry_id = $entry->id;
                $target->save();
                $targets->push($target);
                if ($form->isTeam()) {
                    foreach ($entry->members->pluck('student_id')->unique()->filter(fn ($id) => $students->has($id)) as $studentId) {
                        $target->members()->create(['student_id' => $studentId]);
                    }
                }
            }
            $this->audit($form, 'registrations_imported');
        });
    }

    public function archive(Activity $activity, int $id): void
    {
        $this->activity($activity->id, $activity->school_id === null, 'update');
        DB::transaction(function () use ($activity, $id): void {
            $form = $this->forms($activity)->lockForUpdate()->findOrFail($id);
            $form->forceFill(['archived_at' => now()])->save();
            $this->audit($form, 'archived');
        });
    }

    public function identity(ActivityAssessmentTarget $target, array $mapping = []): string
    {
        if ($target->student_id) {
            return 'student:'.$target->student_id;
        }
        if ($target->scout_unit_id) {
            return 'unit:'.$target->scout_unit_id;
        }
        if ($target->activity_entry_id) {
            return 'entry:'.$target->activity_entry_id;
        }

        return 'target:'.($mapping[$target->id] ?? $target->participant_source_id ?? $target->id);
    }

    public function formRows(ActivityAssessment $form): array
    {
        $form->loadMissing('criteria', 'judges', 'targets.student', 'targets.scoutUnit', 'targets.members.student', 'targets.activityEntry.members', 'targets.scores');
        $judges = $form->judges->whereNull('revoked_at');
        $ready = $form->isPublished() && (! $form->is_special || ($judges->isNotEmpty() && $judges->every(fn ($judge): bool => $judge->finalized_at !== null)));
        $official = $ready && $form->is_special ? app(ActivityJudgeService::class)->rankings($form)->keyBy('target.id') : collect();

        return $form->targets->map(function (ActivityAssessmentTarget $target) use ($form, $judges, $ready, $official): array {
            $criteria = [];
            if ($ready) {
                foreach ($form->criteria as $criterion) {
                    $values = $form->is_special
                        ? $judges->map(fn ($judge) => $judge->scores[$target->id][$criterion->id] ?? null)
                        : collect([$target->scores->firstWhere('activity_assessment_criterion_id', $criterion->id)?->score]);
                    $criteria[$criterion->id] = $values->containsStrict(null) || $criterion->max_score <= 0 ? null
                        : round((float) $values->avg() / $criterion->max_score * 100, 2);
                }
            }
            $score = null;
            if ($ready && $criteria !== [] && ! in_array(null, $criteria, true)) {
                $score = $form->is_special ? ($official->get($target->id)['score'] ?? null)
                    : ($target->assessed_at ? $target->normalized_score : null);
            }

            $members = $target->members->filter(fn ($member): bool => $member->student !== null)->map(fn ($member): array => [
                'student_id' => $member->student_id, 'person_id' => $member->student->person_id, 'name' => $member->student->name,
                'identity' => 'student:'.$member->student_id,
            ])->values();
            if ($form->isTeam() && $target->activityEntry?->activity_id === $form->activity_id) {
                $members = $members->concat($target->activityEntry->members->where('status', 'active')->where('role', 'student')->where('is_reserve', false)
                    ->reject(fn ($member): bool => $member->student_id && $members->contains('student_id', $member->student_id))
                    ->map(fn ($member): array => ['student_id' => null, 'person_id' => null, 'name' => $member->name, 'identity' => 'registration:'.$member->id]));
            }

            $identity = $this->identity($target);
            if ($form->isIndividual() && ! $target->student_id && $target->activityEntry?->activity_id === $form->activity_id) {
                $membersForIdentity = $target->activityEntry->members->where('status', 'active')->where('role', 'student')->where('is_reserve', false);
                if ($membersForIdentity->count() === 1) {
                    $member = $membersForIdentity->first();
                    $identity = match (true) {
                        (bool) $member->student_id => 'student:'.$member->student_id,
                        (bool) $member->user_id => 'user:'.$member->user_id,
                        default => $identity,
                    };
                }
            }

            return ['target_id' => $target->id, 'identity' => $identity, 'manual' => str_starts_with($identity, 'target:') || str_starts_with($identity, 'entry:'),
                'name' => $target->participant_name ?? $target->student?->name ?? $target->scoutUnit?->name ?? 'Peserta',
                'student_id' => $target->student_id, 'person_id' => $target->student?->person_id,
                'members' => $members->all(),
                'score' => $score === null ? null : round((float) $score, 2), 'criteria' => $score === null ? [] : $criteria];
        })->all();
    }

    public function calculate(Activity $activity, array $configuration, bool $finalizing = false): array
    {
        $weights = $configuration['forms'];
        $forms = $this->sourceForms($activity)->with('activity')->whereKey(array_keys($weights))->orderBy('id')
            ->when($finalizing, fn (Builder $query): Builder => $query->lockForUpdate())->get()->keyBy('id');
        $this->ensure($forms->count() === count($weights) && $forms->isNotEmpty() && $forms->pluck('mode')->unique()->count() === 1,
            'Pilih form dengan mode peserta yang sama dari kegiatan ini atau subkegiatan yang dapat diakses.');
        $basis = array_map(fn ($weight): int => (int) round((float) $weight * 100), $weights);
        if ($finalizing && $configuration['method'] === 'weighted') {
            $this->ensure(array_sum($basis) === 10000 && min($basis) > 0, 'Total bobot harus tepat 100% dan setiap bobot lebih dari nol.');
        }
        $mapping = $configuration['mapping'] ?? [];
        $results = $forms->map(fn (ActivityAssessment $form): array => $this->formRows($form));
        $sourceRows = $results->flatten(1)->keyBy('target_id');
        foreach ($mapping as $sourceId => $referenceId) {
            $source = $sourceRows->get($sourceId);
            $reference = $sourceRows->get($referenceId);
            $this->ensure($source && $reference && $source['manual'] && $reference['manual'] && ! isset($mapping[$referenceId]),
                'Pemetaan harus menunjuk ke satu entri atau peserta tanpa identitas tetap dari form yang dipilih.');
        }
        $rows = [];
        foreach ($results as $formId => $formRows) {
            foreach ($formRows as $row) {
                $key = isset($mapping[$row['target_id']]) ? $sourceRows->get($mapping[$row['target_id']])['identity'] : $row['identity'];
                $this->ensure(! array_key_exists($formId, $rows[$key]['scores'] ?? []), 'Satu identitas tercatat lebih dari sekali pada form yang sama.');
                $rows[$key] ??= ['key' => $key, 'name' => $row['name'], 'student_id' => $row['student_id'], 'person_id' => $row['person_id'],
                    'members' => [], 'scores' => [], 'criteria' => [], 'source_status' => [], 'score' => null, 'rank' => null];
                $rows[$key]['scores'][$formId] = $row['score'];
                $rows[$key]['criteria'][$formId] = $row['criteria'];
                $rows[$key]['source_status'][$formId] = $row['score'] === null ? 'unscored' : 'scored';
                $rows[$key]['members'] = collect([...$rows[$key]['members'], ...$row['members']])->unique('identity')->values()->all();
            }
        }
        $excluded = $configuration['disqualified'] ?? [];
        $this->ensure(array_diff($excluded, array_keys($rows)) === [], 'Peserta yang didiskualifikasi harus ada pada form sumber.');
        foreach ($rows as &$row) {
            $row['source_status'] += array_fill_keys(array_keys($weights), 'absent');
            $row['disqualified'] = in_array($row['key'], $excluded, true);
            $row['complete'] = count(array_filter($row['scores'], fn ($value): bool => $value !== null));
            if ($row['disqualified']) {
                continue;
            }
            if ($row['complete'] === count($weights) || ($row['complete'] > 0 && $configuration['missing'] === 'available')) {
                $values = array_filter($row['scores'], fn ($value): bool => $value !== null);
                $weighted = $configuration['method'] === 'weighted';
                $denominator = $weighted ? array_sum(array_intersect_key($basis, $values)) : count($values);
                if ($denominator > 0) {
                    $sum = $weighted ? array_sum(array_map(fn ($formId, $score): float => $score * $basis[$formId], array_keys($values), $values)) : array_sum($values);
                    $row['score'] = round($sum / $denominator, 2);
                }
            }
        }
        unset($row);
        $priority = $configuration['priority'] ?? [];
        $manual = $configuration['manual'] ?? [];
        $rankKey = fn (array $row): array => [$row['score'], ...array_map(fn ($id) => $row['scores'][$id] ?? -1, $priority)];
        foreach (collect($rows)->whereNotNull('score')->groupBy(fn (array $row): string => json_encode($rankKey($row))) as $tied) {
            $orders = $tied->map(fn (array $row) => $manual[$row['key']] ?? null)->filter();
            if ($tied->count() > 1 && $orders->isNotEmpty()) {
                $this->ensure($orders->count() === $tied->count() && $orders->unique()->count() === $tied->count(),
                    'Tetapkan urutan yang berbeda untuk semua peserta dalam kelompok nilai seri.');
            }
        }
        $ranked = $this->rank(array_values($rows), function (array $row) use ($rankKey, $manual): array {
            return [...$rankKey($row), isset($manual[$row['key']]) ? -(int) $manual[$row['key']] : 0];
        });
        if ($finalizing) {
            $this->ensure(collect($ranked)->contains(fn (array $row): bool => $row['rank'] !== null), 'Belum ada peserta yang memenuhi aturan kelengkapan.');
        }
        $awards = $this->awards($ranked, $configuration, $finalizing);
        foreach ($awards as &$award) {
            $source = $forms->get($award['form'] ?? null);
            $award['source_activity_id'] = $source?->activity_id ?? $activity->id;
        }
        unset($award);

        return ['activity' => ['id' => $activity->id, 'name' => $activity->title, 'date' => $activity->start_at?->toDateString()],
            'mode' => $forms->first()->mode, 'forms' => $forms->map(fn ($form): array => ['title' => $form->title, 'weight' => $weights[$form->id],
                'activity_id' => $form->activity_id, 'activity_name' => $form->activity?->title,
                'criteria' => $form->criteria->pluck('name', 'id')->all()])->all(),
            'configuration' => $configuration, 'rows' => $ranked, 'awards' => $awards];
    }

    private function rank(array $rows, callable $key): array
    {
        usort($rows, fn ($left, $right): int => ($left['score'] === null) <=> ($right['score'] === null)
            ?: $key($right) <=> $key($left));
        $previous = null;
        $rank = null;
        foreach ($rows as $index => &$row) {
            if ($row['score'] === null) {
                continue;
            }
            $current = $key($row);
            if ($current !== $previous) {
                $rank = $index + 1;
            }
            $previous = $current;
            $row['rank'] = $rank;
        }
        unset($row);

        return $rows;
    }

    private function awards(array $rows, array $configuration, bool $finalizing): array
    {
        $awards = [];
        $assigned = [];
        foreach ($configuration['awards'] ?? [] as $award) {
            $eligible = array_values(array_filter($rows, fn (array $row): bool => ! $row['disqualified']));
            if (! empty($award['form'])) {
                foreach ($eligible as &$row) {
                    $row['rank'] = null;
                    $row['score'] = empty($award['criterion']) ? ($row['scores'][$award['form']] ?? null)
                        : ($row['criteria'][$award['form']][$award['criterion']] ?? null);
                }
                unset($row);
                $eligible = $this->rank($eligible, fn (array $row): array => [$row['score']]);
            }
            $manual = $award['recipients'] ?? [];
            $winners = array_values(array_filter($eligible, fn (array $row): bool => $manual !== []
                ? in_array($row['key'], $manual, true)
                : ($row['rank'] !== null && $row['rank'] <= $award['count'])));
            $conflict = count($winners) !== (int) $award['count']
                || (! ($configuration['allow_multiple'] ?? true) && collect($winners)->contains(fn (array $row): bool => isset($assigned[$row['key']])));
            if ($finalizing) {
                $this->ensure(! $conflict, 'Selesaikan jumlah penerima, nilai seri, atau konflik penghargaan untuk '.$award['name'].'.');
            }
            foreach ($winners as $winner) {
                $assigned[$winner['key']] = true;
            }
            $awards[] = $award + ['winners' => $winners, 'conflict' => $conflict];
        }

        return $awards;
    }

    public function finalize(Activity $activity, int $id): void
    {
        $this->activity($activity->id, $activity->school_id === null, 'publish');
        DB::transaction(function () use ($activity, $id): void {
            $recap = $this->recaps($activity)->lockForUpdate()->findOrFail($id);
            $this->ensure($recap->snapshot === null, 'Rekap sudah difinalisasi.');
            $snapshot = $this->calculate($activity, $recap->configuration, true);
            $recap->update(['snapshot' => $snapshot + ['finalized_at' => now()->toISOString(), 'finalized_by' => auth()->id(),
                'version' => count($recap->history ?? []) + 1, 'name' => $recap->name, 'description' => $recap->description]]);
            $this->audit($recap, 'finalized', ['version' => $recap->snapshot['version']]);
        });
    }

    public function reopen(Activity $activity, int $id, string $reason): void
    {
        $this->activity($activity->id, $activity->school_id === null, 'publish');
        DB::transaction(function () use ($activity, $id, $reason): void {
            $recap = $this->recaps($activity)->lockForUpdate()->findOrFail($id);
            $this->ensure($recap->snapshot !== null && mb_strlen(trim($reason)) >= 5, 'Masukkan alasan koreksi minimal lima karakter.');
            $recap->forceFill(['history' => [...($recap->history ?? []), ['snapshot' => $recap->snapshot, 'published_at' => $recap->published_at?->toISOString(),
                'awards_published_at' => $recap->awards_published_at?->toISOString(), 'public_visibility' => $recap->public_visibility,
                'awards_visibility' => $recap->awards_visibility,
                'reason' => $reason, 'reopened_at' => now()->toISOString(), 'reopened_by' => auth()->id()]],
                'snapshot' => null, 'published_at' => null, 'awards_published_at' => null,
                'results_published_by' => null, 'awards_published_by' => null])->save();
            $this->audit($recap, 'reopened', ['reason' => $reason]);
        });
    }

    public function audit(ActivityAssessment|ActivityAssessmentRecap $subject, string $action, array $metadata = []): void
    {
        app(AssessmentAuditService::class)->record(action: 'activity_assessment.'.$action, subject: $subject, metadata: $metadata, module: 'activity_assessment');
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['workspace' => $message]);
        }
    }
}
