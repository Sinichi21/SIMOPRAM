<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class SemesterGradeNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private int $schoolId, private string $period, private bool $reopened)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        if (! $notifiable->is_active || ! $notifiable->schoolMemberships()->where('school_id', $this->schoolId)
            ->where('is_active', true)->whereNull('left_at')->exists()) {
            return false;
        }

        $previousTeam = getPermissionsTeamId();
        setPermissionsTeamId($this->schoolId);
        try {
            return $notifiable->canAny(['assessments.scores.view', 'assessments.scores.manage']);
        } finally {
            setPermissionsTeamId($previousTeam);
        }
    }

    /** @return array{title: string, school_id: int} */
    public function toDatabase(User $notifiable): array
    {
        return [
            'title' => ($this->reopened ? 'Nilai dibuka kembali' : 'Nilai difinalisasi').' · '.$this->period,
            'school_id' => $this->schoolId,
        ];
    }
}
