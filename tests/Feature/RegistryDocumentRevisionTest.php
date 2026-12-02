<?php

use App\Livewire\Notifications\Inbox;
use App\Livewire\Reports\DocumentRevision;
use App\Models\AcademicYear;
use App\Models\GudepAchievement;
use App\Models\LetterField;
use App\Models\LetterType;
use App\Models\School;
use App\Models\ScoutGroup;
use App\Models\Student;
use App\Models\User;
use App\Services\BulkDocumentRegistry;
use App\Services\DocumentRecipientCode;
use App\Services\ExternalDocumentRegistry;
use App\Services\LetterAdministrationBootstrapService;
use App\Services\RegistryDocumentRevision;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('approved collective revisions keep the number and accumulate validity across QR versions', function () {
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    $this->withSession(['active_school_id' => $school->id]);
    app(LetterAdministrationBootstrapService::class)->ensureForSchool($school->id);
    $requester = User::factory()->create(['system_role' => 'super_admin']);
    $approver = User::factory()->create(['system_role' => 'super_admin']);
    [$a, $b, $c, $d] = Student::factory()->count(4)->create(['school_id' => $school->id])
        ->map(fn (Student $student): string => 'student:'.$student->id)->all();
    $this->actingAs($requester);
    $batch = app(BulkDocumentRegistry::class)->create([
        'title' => 'Piagam Uji',
        'type_id' => LetterType::query()->where('code', '03')->sole()->id,
        'field_id' => LetterField::query()->where('code', 'C')->sole()->id,
        'administration_type' => 'mabigus',
        'document_date' => '2026-12-01',
        'security_classification' => 'Biasa',
    ], 'collective', 'Kelompok A', [$a, $b], '', str_repeat('d', 48), 'issued');
    $root = $batch->documents()->sole();
    $printCodes = app(DocumentRecipientCode::class)->codes($root);
    expect($printCodes[$b])->toMatch('/^[0-9A-Z]{4}(?:-[0-9A-Z]{4}){2}$/');
    $this->get(route('reports.verify', $root->code))->assertDontSee($printCodes[$b]);
    $this->get(route('reports.published-documents.show', $root->code))->assertSee($printCodes[$b])
        ->assertSee('Tindakan lainnya')->assertSee('document-share');
    $this->get(route('reports.published-documents.revisions.edit', $root->code))->assertOk()->assertSee('Tinjau Dampak Revisi');
    $csvResponse = $this->get(route('reports.published-documents.print-data', ['code' => $root->code, 'download' => 1]))->assertOk();
    expect($csvResponse->streamedContent())->toContain($printCodes[$b], $root->snapshot_checksum, $root->document_number, $root->metadata['type_name']);
    $this->get(route('reports.published-documents.print-data', ['code' => $root->code, 'format' => 'xlsx', 'download' => 1]))
        ->assertDownload('data-pencetakan-versi-1.xlsx');
    $this->post(route('reports.verify-recipient.manual-submit'), ['document_hash' => $root->snapshot_checksum, 'credential' => $printCodes[$b]])
        ->assertOk()->assertSee('Berlaku bagi penerima ini');
    $service = app(RegistryDocumentRevision::class);
    $credentialResponse = $this->post(route('reports.published-documents.recipient-links.issue', $root->code), ['identity' => $b])
        ->assertOk()->assertSee('Bagikan Bukti Verifikasi')->assertSee('Tautan siap dibagikan')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer');
    $token = parse_url($credentialResponse->viewData('shareUrl'), PHP_URL_FRAGMENT);
    $this->assertDatabaseHas('document_recipient_credentials', ['token_hash' => hash('sha256', $token)]);
    $privacyLink = $this->post(route('reports.published-documents.recipient-links.issue', $root->code), [
        'identity' => $b, 'duration' => 7, 'disclosure' => 'status_only', 'purpose' => 'registration',
    ])->assertOk()->assertSee('tanpa nama penerima');
    $privateToken = parse_url($privacyLink->viewData('shareUrl'), PHP_URL_FRAGMENT);
    $stored = DB::table('document_recipient_credentials')->where('token_hash', hash('sha256', $privateToken))->sole();
    expect($stored->purpose)->toBe('registration');
    expect($stored->disclosure)->toBe('status_only');
    expect($stored->created_by)->toBe($requester->id);
    expect($privacyLink->viewData('expiresAt')->diffInDays(now(), true))->toBeBetween(6.99, 7.01);
    $this->post(route('reports.verify-recipient.verify', $root->code), ['credential' => $privateToken])
        ->assertOk()->assertSee('Berlaku bagi penerima ini')->assertDontSee(Student::findOrFail((int) substr($b, 8))->name);
    $this->postJson(route('reports.published-documents.recipient-links.issue', $root->code), ['identity' => $b, 'duration' => 31])
        ->assertUnprocessable()->assertJsonValidationErrors('duration');
    $distribution = route('reports.published-documents.distribute', $root->code);
    $this->post($distribution)->assertRedirect();
    $this->post($distribution)->assertRedirect();
    expect($root->fresh()->distributed_at)->not->toBeNull();
    expect(DB::table('assessment_audit_logs')->where('action', 'document.version.distributed')->where('subject_id', $root->id)->count())->toBe(1);

    $add = $service->propose($root->code, 'add_recipient', '', 'Alasan internal', 'Daftar penerima diperbarui', $c);
    $stale = $service->propose($root->code, 'title', 'Usulan lama', 'Alasan internal', 'Judul diperbarui');
    expect(fn () => app(ExternalDocumentRegistry::class)->transition($add->id, 'issued'))->toThrow(ModelNotFoundException::class);
    $this->get(route('reports.verify', $add->code))->assertNotFound();
    $this->post(route('reports.published-documents.revisions.decide', $add->code), ['decision' => 'approve'])->assertForbidden();
    $this->actingAs($approver);
    $notice = $approver->notifications()->where('data->management_code', $add->code)->sole();
    Livewire::test(Inbox::class)->call('openDocument', $notice->id)
        ->assertRedirect(route('reports.published-documents.show', $add->code));
    expect($notice->fresh()->read_at)->not->toBeNull();
    $this->post(route('reports.published-documents.revisions.decide', $add->code), ['decision' => 'approve'])->assertRedirect();
    $this->post(route('reports.published-documents.revisions.decide', $stale->code), ['decision' => 'approve'])->assertConflict();
    expect($add->fresh()->document_number)->toBe($root->document_number);
    expect($add->fresh()->distributed_at)->toBeNull();
    expect($root->fresh()->recipientValidity($c))->toBe('not_listed_in_version');
    $this->get(route('reports.verify', $add->code))->assertSee('Daftar penerima diperbarui')->assertDontSee('Alasan internal');
    $this->post(route('reports.verify-recipient.verify', $add->code), ['credential' => $token])->assertNotFound();
    $this->post(route('reports.verify-recipient.verify', $root->code), ['credential' => $token])
        ->assertOk()->assertSee('Berlaku')->assertDontSee(Student::findOrFail((int) substr($a, 8))->name);

    $this->actingAs($requester);
    $remove = $service->propose($add->code, 'remove_recipient', '', 'Alasan internal', 'Daftar berubah', $b);
    $this->actingAs($approver);
    $service->decide($remove->code, true);
    expect($root->fresh()->recipientValidity($a))->toBe('valid');
    expect($root->fresh()->recipientValidity($b))->toBe('removed');
    $this->get(route('reports.verify', $root->code))->assertSee('Berlaku Terbatas')
        ->assertSee('Versi dipindai')->assertSee('Versi terbaru')->assertSee('Verifikasi Individu')
        ->assertSee('Daftar berubah')->assertDontSee('Alasan internal');
    $this->get(route('reports.verify-recipient.show', $root->code))->assertOk()
        ->assertSee('Kode Verifikasi Penerima')->assertDontSee($token);
    $this->post(route('reports.verify-recipient.verify', $root->code), ['credential' => strtolower($printCodes[$b])])
        ->assertOk()->assertSee('Tidak lagi berlaku bagi penerima ini');
    $this->post(route('reports.verify-recipient.verify', $root->code), ['credential' => $token])
        ->assertSee('Tidak lagi berlaku bagi penerima ini');
    $this->delete(route('reports.published-documents.recipient-links.revoke', $root->code), ['identity' => $b])->assertRedirect();
    $this->post(route('reports.verify-recipient.verify', $root->code), ['credential' => $token])->assertNotFound();
    $expiring = $this->post(route('reports.published-documents.recipient-links.issue', $root->code), ['identity' => $a])->assertOk();
    $expiredToken = parse_url($expiring->viewData('shareUrl'), PHP_URL_FRAGMENT);
    DB::table('document_recipient_credentials')->where('token_hash', hash('sha256', $expiredToken))->update(['expires_at' => now()->subMinute()]);
    $this->post(route('reports.verify-recipient.verify', $root->code), ['credential' => $expiredToken])->assertNotFound();

    $this->actingAs($requester);
    $readd = $service->propose($remove->code, 'add_recipient', '', 'Alasan internal', 'Penerima ditambahkan', $b);
    $this->actingAs($approver);
    $service->decide($readd->code, true);
    expect($root->fresh()->recipientValidity($b))->toBe('removed');
    expect($readd->fresh()->recipientValidity($b))->toBe('valid');
    $latestExport = app(BulkDocumentRegistry::class)->export($batch->id, 'csv');
    ob_start();
    $latestExport->sendContent();
    $csv = ob_get_clean();
    expect($csv)->toContain($readd->code)->not->toContain($root->code);

    $group = ScoutGroup::query()->create(['name' => 'Gudep Uji']);
    $achievement = GudepAchievement::query()->create([
        'scout_group_id' => $group->id,
        'academic_year_id' => AcademicYear::factory()->create(['school_id' => $school->id])->id,
        'student_id' => (int) substr($a, 8), 'kind' => 'achievement',
        'title' => 'Prestasi anggota', 'awarded_at' => now(),
    ]);
    $this->get(route('reports.published-documents.entity.choose', ['code' => $readd->code, 'entity' => 'prestasi']))
        ->assertOk()->assertSee('Prestasi anggota')->assertDontSee('ID catatan prestasi');
    $this->post(route('reports.published-documents.achievement.store', $readd->code), ['achievement_id' => $achievement->id])->assertRedirect();
    expect($achievement->fresh()->report_verification_id)->toBe($root->id);

    $this->actingAs($requester);
    Livewire::test(DocumentRevision::class, ['code' => $readd->code])
        ->set('added', [$d])->set('removed', [$c])->set('corrected', [$a => 'Nama Terkoreksi'])
        ->set('reason', 'Alasan internal')->set('summary', 'Daftar penerima dikoreksi')
        ->call('review')->assertSee('Tinjau Perubahan')->assertSee('Nama Terkoreksi')
        ->call('submit')->assertHasNoErrors();
    $correction = $service->versions($root)->where('revision_state', 'pending_approval')->latest('revision')->firstOrFail();
    $this->actingAs($approver);
    $service->decide($correction->code, true);
    expect($correction->fresh()->recipientValidity($d))->toBe('valid');
    expect($correction->fresh()->recipientValidity($c))->toBe('not_listed_in_version');
    expect(app(DocumentRecipientCode::class)->codes($correction->fresh())[$b])->toBe($printCodes[$b]);
    $this->post(route('reports.published-documents.print-codes.change', $correction->code), ['identity' => $b, 'operation' => 'rotate'])->assertRedirect();
    $this->post(route('reports.verify-recipient.verify', $correction->code), ['credential' => $printCodes[$b]])->assertNotFound();
    $replacement = app(DocumentRecipientCode::class)->codes($correction->fresh())[$b];
    expect($replacement)->not->toBe($printCodes[$b]);
    $this->post(route('reports.verify-recipient.verify', $correction->code), ['credential' => $replacement])->assertOk();
    $this->get(route('reports.verify', $root->code))->assertSee('Tidak Berlaku');
    expect($correction->fresh()->recipientValidity($a))->toBe('valid');
    $this->get(route('reports.published-documents.show', $correction->code))->assertOk()->assertSee('Riwayat versi');

    $this->post(route('reports.published-documents.revoke', $correction->code), ['reason' => 'Alasan pencabutan'])->assertRedirect();
    $this->get(route('reports.verify', $root->code))->assertSee('Dokumen Dicabut');
    $this->get(route('reports.verify', $readd->code))->assertSee('Dokumen Dicabut');
});
