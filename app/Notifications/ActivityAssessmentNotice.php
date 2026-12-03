<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class ActivityAssessmentNotice extends Notification
{
    public function __construct(private string $title, private ?int $schoolId) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(): array
    {
        return ['title' => $this->title, 'school_id' => $this->schoolId];
    }
}
