<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;

class DocumentIssued extends Notification
{
    public function __construct(private int $schoolId) {}

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array{title: string, school_id: int}
     */
    public function toDatabase(User $notifiable): array
    {
        return [
            'title' => 'Dokumen telah diterbitkan untuk Anda',
            'school_id' => $this->schoolId,
        ];
    }
}
