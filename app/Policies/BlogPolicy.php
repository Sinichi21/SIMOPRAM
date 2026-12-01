<?php

namespace App\Policies;

use App\Models\BlogPost;
use App\Models\User;
use App\Support\SchoolContext;

class BlogPolicy
{
    public function allows(User $user, ?int $schoolId, string $action): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($schoolId === null) {
            return $user->isSuperAdmin();
        }

        $school = app(SchoolContext::class)->school();

        return $school?->id === $schoolId && $school->is_active && ($user->isSuperAdmin()
            || ((int) getPermissionsTeamId() === $schoolId
                && $user->schoolMemberships()->where('school_id', $schoolId)->where('is_active', true)->whereNull('left_at')->exists()
                && $user->can('blog.'.$action)));
    }

    public function preview(User $user, BlogPost $post): bool
    {
        return $this->allows($user, $post->school_id, 'view') || ($post->school_id !== null && $user->is_active && $user->isSuperAdmin());
    }
}
