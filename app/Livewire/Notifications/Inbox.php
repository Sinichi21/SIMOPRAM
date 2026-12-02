<?php

namespace App\Livewire\Notifications;

use App\Notifications\BlogModeration;
use App\Notifications\DocumentIssued;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class Inbox extends Component
{
    use WithPagination;

    #[Locked]
    public bool $compact = false;

    public bool $unreadOnly = false;

    public bool $previewLoaded = false;

    public function loadPreview(): void
    {
        $this->previewLoaded = true;
    }

    public function updatedUnreadOnly(): void
    {
        $this->resetPage();
    }

    public function markRead(string $id): void
    {
        $notification = $this->notifications()->whereKey($id)->first();
        abort_if($notification === null, 404);
        $notification->markAsRead();
        $this->dispatch('inbox-changed');
    }

    public function markAllRead(): void
    {
        $this->notifications()->whereNull('read_at')->update(['read_at' => now()]);
        $this->dispatch('inbox-changed');
    }

    public function openDocument(string $id): void
    {
        abort_unless(auth()->user()?->can('report_verifications.view'), 403);
        $notification = $this->notifications()->where('type', DocumentIssued::class)->whereKey($id)->first();
        $code = $notification?->data['management_code'] ?? null;
        abort_unless(is_string($code) && preg_match('/^[a-f0-9]{48}$/D', $code), 404);
        $notification->markAsRead();
        $this->redirectRoute('reports.published-documents.show', ['code' => $code]);
    }

    #[On('inbox-changed')]
    public function refreshInbox(): void {}

    public function render(): View
    {
        $notifications = $this->notifications();
        $unread = (clone $notifications)->whereNull('read_at')->count();

        return view('livewire.notifications.inbox', [
            'unread' => $unread,
            'preview' => $this->compact && $this->previewLoaded
                ? (clone $notifications)->orderByDesc('created_at')->orderByDesc('id')->limit(5)->get()
                : null,
            'items' => $this->compact ? null : $notifications
                ->when($this->unreadOnly, fn ($query) => $query->whereNull('read_at'))
                ->orderByDesc('created_at')->orderByDesc('id')->simplePaginate(20),
            'pollInterval' => min(3600, max(30, (int) config('notifications.poll_interval'))),
            'mode' => in_array(config('notifications.mode'), ['realtime', 'hybrid'], true) ? config('notifications.mode') : 'polling',
            'recipientId' => auth()->id(),
            'blogType' => BlogModeration::class,
            'documentType' => DocumentIssued::class,
        ])->layout('layouts.app', ['title' => 'Notifikasi']);
    }

    private function notifications(): MorphMany
    {
        $user = auth()->user();
        abort_unless($user?->is_active, 403);
        $schoolId = app(SchoolContext::class)->id();

        return $user->notifications()->where(function (Builder $query) use ($schoolId): void {
            $query->whereNull('data->school_id');
            if ($schoolId !== null) {
                $query->orWhere('data->school_id', $schoolId);
            }
        });
    }
}
