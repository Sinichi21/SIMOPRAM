<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\GudepWorkflowNotice;
use Illuminate\Notifications\DatabaseNotification;
use Ramsey\Uuid\Uuid;

final class GudepWorkflowNotifications
{
    /** @param list<int|null>|null $recipients Limit to people involved, or null for all eligible approvers. */
    public function send(int $schoolId, string $permission, string $viewPermission, string $key, string $title, ?array $recipients = null): void
    {
        $users = User::query()->where('is_active', true)
            ->whereHas('schoolMemberships', fn ($membership) => $membership->where('school_id', $schoolId)->where('is_active', true)->whereNull('left_at'))
            ->when($recipients !== null, fn ($query) => $query->whereKey(array_values(array_filter($recipients))));
        $before = getPermissionsTeamId();
        setPermissionsTeamId($schoolId);
        try {
            foreach ($users->lazyById() as $user) {
                if ($user->getKey() === auth()->id() || ! $user->can($permission) || ! $user->can($viewPermission)) {
                    continue;
                }
                $notice = new GudepWorkflowNotice($title, $schoolId);
                DatabaseNotification::query()->firstOrCreate(
                    ['id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "simpram:gudep:$schoolId:$key:{$user->id}")->toString()],
                    ['type' => GudepWorkflowNotice::class, 'notifiable_type' => $user->getMorphClass(),
                        'notifiable_id' => $user->id, 'data' => $notice->toDatabase()],
                );
            }
        } finally {
            setPermissionsTeamId($before);
        }
    }
}
