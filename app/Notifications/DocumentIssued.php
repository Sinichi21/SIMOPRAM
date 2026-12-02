<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;

class DocumentIssued extends Notification
{
    public function __construct(
        private int $schoolId,
        private string $title = 'Dokumen telah diterbitkan untuk Anda',
        private ?string $managementCode = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array{title: string, school_id: int, management_code?: string}
     */
    public function toDatabase(User $notifiable): array
    {
        $data = [
            'title' => $this->title,
            'school_id' => $this->schoolId,
        ];

        if ($this->managementCode !== null) {
            $data['management_code'] = $this->managementCode;
        }

        return $data;
    }
}
