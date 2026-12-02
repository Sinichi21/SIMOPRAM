<?php

use App\Events\InboxChanged;
use App\Livewire\Notifications\Inbox;
use App\Models\School;
use App\Models\User;
use App\Support\SchoolContext;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

test('the notification center requires authentication', function () {
    $this->get(route('notifications.index'))->assertRedirect(route('login'));
});

test('a global administrator can open the notification center without choosing a school', function () {
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->get(route('notifications.index'))->assertOk()->assertSee('Belum ada notifikasi.');
});

test('the inbox polls and updates only the authenticated recipient and active school', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    app(SchoolContext::class)->set($school);

    $create = fn (User $recipient, string $title, ?int $schoolId) => $recipient->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'data' => ['title' => $title, 'school_id' => $schoolId],
    ]);
    $own = $create($user, 'Notifikasi sekolah aktif', $school->id);
    $global = $create($user, 'Notifikasi global', null);
    $foreignSchool = $create($user, 'Notifikasi sekolah lain', $otherSchool->id);
    $foreignUser = $create($otherUser, 'Notifikasi akun lain', $school->id);

    Livewire::actingAs($user)->test(Inbox::class, ['compact' => true])
        ->assertDontSee('Notifikasi sekolah aktif')
        ->call('loadPreview')
        ->assertSee('Notifikasi sekolah aktif')
        ->assertDontSee('Notifikasi sekolah lain');

    $inbox = Livewire::actingAs($user)->test(Inbox::class)
        ->assertSeeHtml('wire:poll.30s.visible')
        ->assertSee('Notifikasi sekolah aktif')
        ->assertSee('Notifikasi global')
        ->assertDontSee('Notifikasi sekolah lain')
        ->assertDontSee('Notifikasi akun lain');
    $incoming = $create($user, 'Notifikasi baru', $school->id);
    $inbox->call('refreshInbox')->assertSee('Notifikasi baru')
        ->call('markRead', $own->id)->set('unreadOnly', true)
        ->assertDontSee('Notifikasi sekolah aktif')
        ->call('markAllRead')->assertSee('Belum ada notifikasi.');

    expect($global->fresh()->read_at)->not->toBeNull()
        ->and($incoming->fresh()->read_at)->not->toBeNull()
        ->and($foreignSchool->fresh()->read_at)->toBeNull()
        ->and($foreignUser->fresh()->read_at)->toBeNull();
    Livewire::test(Inbox::class)->call('markRead', $foreignUser->id)->assertNotFound();
    Livewire::test(Inbox::class)->call('markRead', $foreignSchool->id)->assertNotFound();
});

test('hybrid and realtime use the connection controller instead of routine Livewire polling', function (string $mode) {
    config(['notifications.mode' => $mode]);

    Livewire::actingAs(User::factory()->create())->test(Inbox::class, ['compact' => true])
        ->assertSeeHtml('x-data="simpramInbox(')
        ->assertDontSeeHtml('wire:poll.');
})->with(['hybrid', 'realtime']);

test('private inbox signatures are issued only to the matching user', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    require base_path('routes/channels.php');
    $user = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($user)->postJson('/broadcasting/auth', [
        'channel_name' => 'private-inbox.'.$user->id,
        'socket_id' => '123.456',
    ])->assertOk()->assertJsonStructure(['auth']);
    $this->postJson('/broadcasting/auth', [
        'channel_name' => 'private-inbox.'.$other->id,
        'socket_id' => '123.456',
    ])->assertForbidden();
});

test('database delivery is atomic and broadcasts only an after-commit invalidation', function () {
    config(['notifications.mode' => 'hybrid']);
    Queue::fake();
    $user = User::factory()->create();
    $notification = new class extends Notification
    {
        public function via(User $user): array
        {
            return ['database'];
        }

        public function toDatabase(User $user): array
        {
            return ['title' => 'Internal document title'];
        }
    };

    DB::beginTransaction();
    $user->notify(clone $notification);
    Queue::assertNothingPushed();
    DB::rollBack();
    expect($user->notifications()->count())->toBe(0);

    DB::transaction(fn () => $user->notify(clone $notification));

    expect($user->notifications()->count())->toBe(1);
    Queue::assertPushedOn('broadcasts', BroadcastEvent::class, fn (BroadcastEvent $broadcast): bool => $broadcast->event instanceof InboxChanged
        && $broadcast->event->broadcastWith() === []);
});
