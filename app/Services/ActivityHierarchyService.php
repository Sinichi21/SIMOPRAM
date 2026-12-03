<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\User;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class ActivityHierarchyService
{
    /** @return Collection<int, Activity> */
    public function accessibleChildren(Activity $activity, ?User $user): Collection
    {
        if ($activity->parent_activity_id !== null || ! $user?->is_active) {
            return new Collection;
        }

        return $this->accessibleActivities($activity, $user)->where('parent_activity_id', $activity->id)
            ->whereKeyNot($activity->id)->orderBy('title')->orderBy('id')->get();
    }

    public function accessibleActivities(Activity $activity, User $user): Builder
    {
        if ($activity->school_id === null) {
            return app(GlobalActivityAccess::class)->available($user);
        }
        abort_unless($user->is_active && app(SchoolContext::class)->id() === $activity->school_id, 404);
        $filter = app(ActivityAssignmentFilter::class);

        return $filter->apply(Activity::query()->where('school_id', $activity->school_id), $user,
            $activity->school_id, $filter->defaultMode($user), null);
    }

    /** @param list<int> $ids */
    public function authorizeSources(Activity $activity, array $ids): void
    {
        if ($ids !== []) {
            $user = auth()->user();
            abort_unless($user && $this->accessibleActivities($activity, $user)->withTrashed()->whereKey($ids)->count() === count($ids), 403);
        }
    }

    /** @param list<int> $selected @return Collection<int, Activity> */
    public function sources(Activity $activity, string $scope, array $selected = []): Collection
    {
        $sources = new Collection([$activity]);
        if ($scope === 'self') {
            return $sources;
        }
        $children = $this->accessibleChildren($activity, auth()->user());
        if ($scope === 'selected') {
            $children = $children->whereIn('id', $selected);
            if ($selected === [] || $children->count() !== count($selected)) {
                throw ValidationException::withMessages(['subactivityIds' => 'Pilih subkegiatan yang dapat diakses dalam agenda ini.']);
            }
        }

        return $sources->merge($children);
    }

    public function assignParent(Activity $activity, ?int $parentId): void
    {
        if ($activity->exists && $activity->getOriginal('parent_activity_id') === $parentId) {
            return;
        }
        if ($parentId === null) {
            $activity->parent_activity_id = null;

            return;
        }
        $parent = Activity::withoutGlobalScope('school')->where('school_id', $activity->school_id)
            ->whereNull('parent_activity_id')->lockForUpdate()->find($parentId);
        if (! $parent || $parentId === $activity->id || ($activity->exists && $activity->subActivities()->withoutGlobalScope('school')->exists())) {
            throw ValidationException::withMessages(['parentActivityId' => 'Pilih agenda utama yang valid. Agenda yang sudah memiliki subagenda tidak dapat dijadikan subagenda.']);
        }
        if ($activity->school_id === null) {
            app(GlobalActivityAccess::class)->authorize($parent);
        } else {
            abort_unless(app(SchoolContext::class)->id() === $activity->school_id && auth()->user()?->can('activities.update'), 403);
        }
        $activity->parent_activity_id = $parent->id;
    }
}
