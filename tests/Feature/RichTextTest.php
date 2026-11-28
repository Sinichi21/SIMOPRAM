<?php

use App\Http\Resources\Api\V1\ActivityResource;
use App\Livewire\Admin\PublicContent;
use App\Livewire\Announcements\Manage;
use App\Livewire\Settings\LandingContent;
use App\Models\Activity;
use App\Models\Announcement;
use App\Models\LandingPageSetting;
use App\Models\School;
use App\Models\User;
use App\Services\RichText;
use App\Support\SchoolContext;
use Livewire\Livewire;

test('rich text preserves safe formatting and removes unsupported embeds and active content', function () {
    $input = '<h2 onclick="run()">Agenda</h2><script>hidden()</script><form><p>Form</p></form>'
        .'<p style="position:fixed;text-align:center"><span style="color:#123456;background-image:url(example)">Teks</span>'
        .'<a href="java&#x0A;script:void(0)">tautan</a><a href="https://example.org" target="_blank">Aman</a>'
        .'<img src="/private/1" onerror="run()"></p><table><tr><td colspan="2">Sel</td></tr></table>';

    $safe = RichText::html($input);

    expect($safe)->toContain('<h2>Agenda</h2>', 'text-align: center', 'color: #123456', 'rel="noopener noreferrer"', 'colspan="2"')
        ->not->toContain('onclick', 'onerror', 'hidden()', '<form', 'position', 'background-image', 'javascript', '/private/1');
    expect(RichText::html($safe))->toBe($safe);
});

test('legacy text keeps line breaks and excerpts decode structured content', function () {
    expect(RichText::html("A & B\nBaris kedua"))->toBe("A &amp; B<br>\nBaris kedua");
    expect(RichText::excerpt('<p>A &amp; B</p><p>Baris kedua</p>', 60))->toBe('A & B Baris kedua');
    expect((new ActivityResource(new Activity(['description' => '<p>Satu</p><p>Dua</p>'])))->toArray(request())['description'])->toBe("Satu\nDua");
});

test('school profile toolbar renders accessible SVG icons', function () {
    $user = User::factory()->create(['system_role' => 'super_admin']);
    $school = School::factory()->create();

    $html = Livewire::actingAs($user)->test(LandingContent::class, ['school' => $school])->html();
    $document = new DOMDocument;
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);

    foreach (['Urungkan', 'Ulangi', 'Daftar poin', 'Daftar nomor', 'Kutipan', 'Kurangi inden', 'Tambah inden'] as $label) {
        expect($xpath->query("//button[@aria-label='{$label}']/svg[@aria-hidden='true']")->length)->toBe(1);
    }
    expect($html)->toContain('Tulis konten di sini...')->not->toContain('Tulis konten di sini?');
});

test('global settings persist and render two independently edited rich descriptions', function () {
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']));
    Livewire::test(LandingContent::class)
        ->set('content.hero_description', '<p><strong>Pramuka aktif</strong></p>')
        ->set('content.registration_description', '<p><em>Pendaftaran terbuka</em></p>')
        ->call('save')->assertHasNoErrors();

    expect(LandingPageSetting::contentForPage()['hero_description'])->toBe('<p><strong>Pramuka aktif</strong></p>');
    $this->get(route('home'))->assertSee('<strong>Pramuka aktif</strong>', false)->assertSee('<em>Pendaftaran terbuka</em>', false);
});

test('school page renders a formatted profile independently of other tenants', function () {
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']));
    $school = School::factory()->create();
    $other = School::factory()->create();

    Livewire::test(LandingContent::class, ['school' => $school])
        ->set('content.profile', '<h3>Profil Garuda</h3><p data-ignore="true">Berlatih bersama.</p>')
        ->call('save')->assertHasNoErrors();

    expect($school->fresh()->profile)->toBe('<h3>Profil Garuda</h3><p>Berlatih bersama.</p>');
    $this->get(route('schools.landing', $school))->assertSee('<h3>Profil Garuda</h3>', false);
    $this->get(route('schools.landing', $other))->assertDontSee('Profil Garuda');
});

test('meaningless or excessive rich text is rejected', function (string $body) {
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']));

    Livewire::test(LandingContent::class)->set('content.hero_description', $body)
        ->call('save')->assertHasErrors('content.hero_description');

    $this->assertDatabaseCount('landing_page_settings', 0);
})->with([
    'non-breaking whitespace' => ['<p>&nbsp;<br></p>'],
    'discarded content' => ['<script>hidden()</script>'],
    'visible character limit' => ['<p>'.str_repeat('a', 3001).'</p>'],
    'HTML payload limit' => ['<p>'.str_repeat('<strong>a</strong>', 4000).'</p>'],
]);

test('public activity and announcement support formatted creation and editing', function (string $kind, string $model, string $route, string $column) {
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']));
    $editor = Livewire::test(PublicContent::class, ['kind' => $kind])
        ->set('title', 'Materi Garuda')->set('body', '<h2>Jadwal</h2><p>Baris awal</p>')
        ->set('startsAt', now()->toDateTimeString())->set('endsAt', now()->addDay()->toDateTimeString())
        ->set('status', 'published')->call('save')->assertHasNoErrors();
    $record = $model::query()->sole();
    expect($record->$column)->toBe('<h2>Jadwal</h2><p>Baris awal</p>');

    $editor->call('edit', $record->id)->assertSet('body', $record->$column)
        ->set('body', '<p><strong>Jadwal baru</strong></p><script>hidden()</script>')
        ->call('save')->assertHasNoErrors();

    expect($record->fresh()->$column)->toBe('<p><strong>Jadwal baru</strong></p>');
    $this->get(route($route, $record->id))->assertSee('<strong>Jadwal baru</strong>', false)->assertDontSee('hidden()');
})->with([
    'activity' => ['activities', Activity::class, 'public.activities.show', 'description'],
    'announcement' => ['announcements', Announcement::class, 'public.announcements.show', 'body'],
]);

test('school announcements retain formatted body through a rejected edit and a successful save', function () {
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']));
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    Livewire::test(Manage::class)
        ->set('title', 'Informasi latihan')
        ->set('body', '<p><strong>Selasa</strong></p>')
        ->set('target_types', ['all_students'])
        ->call('save')->assertHasNoErrors();
    $record = Announcement::query()->sole();
    expect($record->school_id)->toBe($school->id);

    Livewire::test(Manage::class, ['announcementId' => $record->id])->assertSet('body', '<p><strong>Selasa</strong></p>')
        ->set('body', '<blockquote><p>Rabu</p></blockquote>')
        ->set('title', '')->call('save')->assertHasErrors('title')
        ->assertSet('body', '<blockquote><p>Rabu</p></blockquote>')
        ->set('title', 'Perubahan jadwal')->call('save')->assertHasNoErrors();

    expect($record->fresh()->body)->toBe('<blockquote><p>Rabu</p></blockquote>');
});
