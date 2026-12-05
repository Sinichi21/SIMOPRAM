<?php

use App\Livewire\Blog\Manage;
use App\Models\ActivityLog;
use App\Models\BlogPost;
use App\Models\BlogTerm;
use App\Models\School;
use App\Models\User;
use App\Services\BlogService;
use App\Support\AutosaveChanges;
use App\Support\SchoolContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function blogActor(?School $school = null, array $permissions = []): User
{
    $user = User::factory()->create(['system_role' => $school ? 'user' : 'super_admin']);
    if ($school) {
        $user->schoolMemberships()->create(['school_id' => $school->id, 'is_active' => true, 'joined_at' => now()]);
        app(SchoolContext::class)->set($school);
        setPermissionsTeamId($school->id);
        $user->givePermissionTo(Permission::whereIn('name', $permissions)->get());
    }

    return $user;
}

function blogInput(string $title = 'Latihan Garuda'): array
{
    return ['title' => $title, 'slug' => '', 'content' => '<p><strong>Artikel</strong></p><script>removed()</script>'];
}

test('global draft saves through the CMS, sanitizes HTML and publishes independently', function () {
    $user = blogActor();
    $component = Livewire::actingAs($user)->test(Manage::class, ['global' => true])
        ->call('edit')->set('article.title', 'Kabar SIMPRAM')->set('article.content', blogInput()['content'])
        ->call('save')->assertHasNoErrors();
    $post = BlogPost::query()->sole();

    expect($post->content)->toBe('<p><strong>Artikel</strong></p>');
    $this->get($post->publicUrl())->assertNotFound();
    $this->get(route('blog.admin.preview', $post))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $component->call('changeStatus', $post->id, 'publish')->assertHasNoErrors();

    $this->get($post->publicUrl())->assertOk()->assertSee('<strong>Artikel</strong>', false)->assertDontSee('removed()');
});

test('autosave uses the existing blog draft revision and refuses published content', function () {
    $user = blogActor();
    $component = Livewire::actingAs($user)->test(Manage::class, ['global' => true])
        ->call('edit')->set('article.title', 'Kabar Pramuka')->set('article.content', '<p>Awal</p>')
        ->call('save')->assertHasNoErrors();
    $post = BlogPost::query()->sole();
    $scope = AutosaveChanges::scope('blog', $post->id);

    $component->call('autosave', $scope, $post->id, ['content' => ['base' => '<p>Awal</p>', 'value' => '<p>Baru</p><script>removed()</script>']])
        ->assertSet('article.content', '<p>Baru</p>');
    expect($post->fresh()->status)->toBe('draft');
    expect($post->fresh()->revision)->toBe(2);
    $this->get($post->publicUrl())->assertNotFound();

    $component->call('changeStatus', $post->id, 'publish')->assertHasNoErrors()
        ->call('autosave', $scope, $post->id, ['title' => ['base' => 'Kabar Pramuka', 'value' => 'Perubahan publik']])
        ->assertReturned(['error' => 'Artikel harus berstatus draft agar dapat disimpan otomatis.']);
    expect($post->fresh()->title)->toBe('Kabar Pramuka');
});

test('tenant grants cannot create globally or publish without permission', function () {
    $school = School::factory()->create();
    $user = blogActor($school, ['blog.view', 'blog.create']);
    $blog = app(BlogService::class);
    $draft = $blog->save($user, $school->id, null, blogInput(), null, false);

    $this->actingAs($user)->withSession(['active_school_id' => $school->id])->get(route('blog.admin.global'))->assertForbidden();
    Livewire::test(Manage::class)->call('changeStatus', $draft->id, 'publish')->assertForbidden();
    expect($draft->fresh()->status)->toBe('draft');
});

test('cross publication retains a single article, rejects stale review and withdraws approval on substantive edit', function () {
    $school = School::factory()->create();
    $editor = blogActor($school, config('blog.permissions'));
    $admin = blogActor();
    $blog = app(BlogService::class);
    $post = $blog->save($editor, $school->id, null, blogInput(), null, false);
    $blog->transition($editor, $school->id, $post->id, 'publish');
    $blog->moderate($editor, $school->id, $post->id, 'request', 'Silakan tinjau.');
    $blog->moderate($editor, $school->id, $post->id, 'request');
    $pending = $post->publications()->sole();

    $this->get(route('blog.index'))->assertDontSee($post->title);
    $blog->moderate($admin, null, $post->id, 'approve', reviewId: $pending->id, revision: 1);
    $this->get(route('blog.index'))->assertSee($post->publicUrl());
    $this->get($post->publicUrl())->assertSee('<link rel="canonical" href="'.$post->publicUrl().'">', false);
    $this->assertDatabaseCount('blog_posts', 1);

    $changed = blogInput();
    $changed['content'] = '<p>Versi baru.</p>';
    $blog->save($editor, $school->id, $post->id, $changed, null, false);
    expect(fn () => $blog->moderate($admin, null, $post->id, 'curate', reviewId: $pending->id, revision: 1))
        ->toThrow(ValidationException::class);
    $this->get(route('blog.index'))->assertDontSee($post->title);
    $this->get($post->publicUrl())->assertSee('Versi baru.');
    expect($pending->fresh()->status)->toBe('revoked');

    $blog->moderate($admin, null, $post->id, 'curate', revision: 2);
    $active = $post->activePublication()->sole();
    expect($active->kind)->toBe('admin_curated');
    expect(ActivityLog::query()->where('module', 'blog')->where('description', 'Moderasi blog: curate')->exists())->toBeTrue();
    expect($editor->notifications()->count())->toBeGreaterThan(0);
    $blog->moderate($admin, null, $post->id, 'revoke', 'Tarik dari kurasi.', $active->id, 2);
    $this->get(route('blog.index'))->assertDontSee($post->title);
    $this->get($post->publicUrl())->assertOk();
});

test('public routing resolves identical slugs per tenant and applies schedule and blog settings', function () {
    $first = School::factory()->create();
    $other = School::factory()->create();
    $article = BlogPost::factory()->for($first)->published()->create(['slug' => 'latihan', 'title' => 'Sekolah Pertama']);
    $foreign = BlogPost::factory()->for($other)->published()->create(['slug' => 'latihan', 'title' => 'Sekolah Kedua']);
    $future = BlogPost::factory()->for($first)->create(['status' => 'scheduled', 'published_at' => now()->addHour()]);

    $this->get($article->publicUrl())->assertOk()->assertSee('Sekolah Pertama')->assertDontSee('Sekolah Kedua');
    $this->get($foreign->publicUrl())->assertOk()->assertSee('Sekolah Kedua');
    $this->get($future->publicUrl())->assertNotFound();
    $this->get(route('blog.school.alias', [$first->slug, 'latihan', 'q' => 'latihan']))->assertStatus(301)->assertRedirect($article->publicUrl().'?q=latihan');
    $this->travel(2)->hours();
    $this->get($future->publicUrl())->assertOk();

    app(SchoolContext::class)->set($first);
    $blog = app(BlogService::class);
    $blog->saveSettings(blogActor(), $first->id, ['title' => 'Blog', 'enabled' => false, 'show_landing' => true, 'landing_limit' => 6, 'page_size' => 12]);
    $this->get($article->publicUrl())->assertNotFound();
    $this->get(route('blog.school.index', $first->slug))->assertNotFound();
});

test('draft images are private and foreign categories cannot be assigned', function () {
    Storage::fake('local');
    $school = School::factory()->create();
    $other = School::factory()->create();
    $tenant = blogActor($school, config('blog.permissions'));
    $term = BlogTerm::factory()->create(['school_id' => $other->id]);
    $blog = app(BlogService::class);

    expect(fn () => $blog->save($tenant, $school->id, null, blogInput() + ['category_id' => $term->id], null, false))
        ->toThrow(ValidationException::class);
    $post = $blog->save($tenant, $school->id, null, blogInput() + ['image_alt' => 'Foto latihan'],
        UploadedFile::fake()->image('latihan.jpg'), false);
    Storage::disk('local')->assertExists($post->image_path);

    $foreign = blogActor($other, config('blog.permissions'));
    $this->actingAs($foreign)->withSession(['active_school_id' => $other->id])->get(route('blog.admin.preview', $post))->assertNotFound();
    $this->get(route('blog.admin.media', $post))->assertNotFound();
    $this->get(route('blog.media', $post))->assertNotFound();
});

test('the landing feed caps the combined selection at six with featured posts included', function () {
    BlogPost::factory()->published()->count(6)->create();
    $school = School::factory()->create();
    $tenant = BlogPost::factory()->for($school)->published()->create(['title' => 'Pilihan lintas sekolah']);
    $blog = app(BlogService::class);
    $admin = blogActor();
    $blog->moderate($admin, null, $tenant->id, 'curate', revision: 1);
    $blog->moderate($admin, null, $tenant->id, 'feature', reviewId: $tenant->activePublication()->sole()->id, revision: 1);

    $this->get(route('home'))->assertOk()->assertViewHas('blogPosts', fn ($posts) => $posts->count() === 6 && $posts->first()->id === $tenant->id);
});

test('inline images become public only after being referenced by a published version', function () {
    Storage::fake('local');
    $admin = blogActor();
    $blog = app(BlogService::class);
    $draft = $blog->save($admin, null, null, blogInput(), null, false);
    $key = $blog->attachImage($admin, null, $draft->id, UploadedFile::fake()->image('artikel.jpg'), 'Foto isi', 'Keterangan aman');
    $url = route('blog.media.inline', [$draft, $key]);
    $path = $draft->fresh()->inline_media[$key]['path'];

    $this->get($url)->assertNotFound();
    $this->actingAs($admin)->get(route('blog.admin.inline', [$draft, $key]))->assertOk();
    $draftData = array_replace(blogInput(), ['content' => "<p>Berita</p><p>[[gambar:{$key}]]</p>"]);
    $blog->save($admin, null, $draft->id, $draftData, null, false);
    $blog->transition($admin, null, $draft->id, 'publish');

    $this->get($url)->assertOk();
    $this->get($draft->publicUrl())->assertSee('Keterangan aman')->assertDontSee('[[gambar:');
    $blog->save($admin, null, $draft->id, blogInput(), null, false);
    $this->get($url)->assertNotFound();
    Storage::disk('local')->assertMissing($path);
});

test('global slug uniqueness and image validation are enforced server-side', function () {
    $admin = blogActor();
    $blog = app(BlogService::class);
    $blog->save($admin, null, null, blogInput(), null, false);
    expect(fn () => $blog->save($admin, null, null, blogInput(), null, false))->toThrow(ValidationException::class);
    expect(fn () => $blog->save($admin, null, null, blogInput('Gambar tidak valid') + ['image_alt' => 'SVG'],
        UploadedFile::fake()->create('image.svg', 2, 'image/svg+xml'), false))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('blog_posts', 1);
});

test('rejection keeps local publication and archived or deleted articles are inaccessible', function () {
    $school = School::factory()->create();
    $editor = blogActor($school, config('blog.permissions'));
    $admin = blogActor();
    $blog = app(BlogService::class);
    $post = $blog->save($editor, $school->id, null, blogInput(), null, false);
    $blog->transition($editor, $school->id, $post->id, 'publish');
    $blog->moderate($editor, $school->id, $post->id, 'request');
    $approval = $post->activePublication()->sole();
    $blog->moderate($admin, null, $post->id, 'reject', 'Mohon perbaiki ringkasan.', $approval->id, 1);

    expect($approval->fresh()->status)->toBe('rejected');
    $this->get($post->publicUrl())->assertOk();
    $this->get(route('blog.index'))->assertDontSee($post->title);
    $blog->transition($editor, $school->id, $post->id, 'archive');
    $this->get($post->publicUrl())->assertNotFound();
    $blog->transition($editor, $school->id, $post->id, 'delete');
    $this->assertSoftDeleted($post);
});
