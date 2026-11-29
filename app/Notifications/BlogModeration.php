<?php

namespace App\Notifications;

use App\Models\BlogPost;
use App\Models\User;
use Illuminate\Notifications\Notification;

class BlogModeration extends Notification
{
    public function __construct(private BlogPost $post, private string $action, private ?string $note, private bool $global) {}

    public function via(User $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(User $notifiable): array
    {
        return ['title' => $this->post->title, 'school' => $this->post->school?->name,
            'school_id' => $this->global ? null : $this->post->school_id, 'action' => $this->action,
            'note' => $this->note, 'url' => route($this->global ? 'blog.admin.global' : 'blog.admin.school')];
    }
}
