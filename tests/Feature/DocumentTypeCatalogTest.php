<?php

use App\Livewire\Letters\DocumentTypes;
use App\Livewire\Reports\PublishedDocuments\Index;
use App\Models\LetterField;
use App\Models\LetterType;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\User;
use App\Services\ExternalDocumentRegistry;
use App\Services\LetterAdministrationBootstrapService;
use App\Services\LetterTypeCatalog;
use App\Support\SchoolContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('issuing permission does not grant inline document type creation', function () {
    $this->seed(RolePermissionSeeder::class);
    $school = School::factory()->create();
    $user = catalogSchoolUser($school, ['report_verifications.view', 'report_verifications.manage']);

    Livewire::test(Index::class)->call('openRegistry')
        ->assertDontSeeHtml('data-select-search-create="true"')
        ->call('addDocumentType', 'Jenis terlarang')->assertForbidden();
    $this->get(route('letters.document-types'))->assertForbidden();
    expect(LetterType::query()->where('name', 'Jenis terlarang')->exists())->toBeFalse();

    $user->givePermissionTo('document_types.create');
    Livewire::test(Index::class)->call('openRegistry')
        ->assertSeeHtml('data-select-search-create="true"')
        ->call('addDocumentType', 'Piagam   Pelatihan')->assertHasNoErrors();
    $type = LetterType::query()->where('name', 'Piagam Pelatihan')->sole();
    expect($type->school_id)->toBe($school->id);
    Livewire::test(Index::class)->call('openBulkRegistry')->call('addDocumentType', '  PIAGAM pelatihan  ')
        ->assertSet('registry.type_id', $type->id);
    expect(LetterType::query()->where('name', 'Piagam Pelatihan')->count())->toBe(1);
});

test('master filters isolate local rows and only superadmins can change global rows', function () {
    $this->seed(RolePermissionSeeder::class);
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    $admin = User::factory()->create(['system_role' => 'super_admin']);
    $this->actingAs($admin);
    Livewire::test(DocumentTypes::class)->set('newDocumentType', 'Piagam Bersama')->call('save')
        ->assertHasNoErrors()->assertSee('Piagam Bersama');
    $global = LetterType::query()->where('name', 'Piagam Bersama')->sole();
    expect($global->school_id)->toBeNull();
    $other = LetterType::withoutGlobalScope('school')->create([
        'school_id' => $otherSchool->id, 'code' => '05', 'name' => 'Dokumen Sekolah Luar',
    ]);

    catalogSchoolUser($school, ['document_types.view', 'document_types.create', 'document_types.update']);
    $this->get(route('letters.document-types'))->assertOk();
    Livewire::test(DocumentTypes::class)->assertSee('Piagam Bersama')->assertDontSee($other->name)
        ->set('newDocumentType', 'Piagam Regu')->call('save')->assertHasNoErrors()
        ->set('scope', 'global')->assertSee('Piagam Bersama')->assertDontSee('Piagam Regu')
        ->set('scope', 'school')->set('search', 'Piagam Regu')->assertSee('Piagam Regu')->assertDontSee('Piagam Bersama');
    $local = LetterType::query()->where('name', 'Piagam Regu')->sole();
    Livewire::test(DocumentTypes::class)->call('edit', $local->id)->set('active', false)->call('save')
        ->set('status', 'inactive')->assertSee('Piagam Regu')->assertSee('Nonaktif');
    Livewire::test(DocumentTypes::class)->call('edit', $global->id)->assertForbidden();
    Livewire::test(DocumentTypes::class)->call('edit', $other->id)->assertNotFound();
    Livewire::test(DocumentTypes::class)->set('global', true)->set('newDocumentType', 'Global Ilegal')->call('save')->assertForbidden();
    Livewire::test(DocumentTypes::class)->set('newDocumentType', ' PIAGAM   BERSAMA ')->call('save')->assertHasNoErrors();
    expect(LetterType::withoutGlobalScope('school')->where('name', 'Piagam Bersama')->count())->toBe(1);

    $this->actingAs($admin);
    Livewire::test(DocumentTypes::class)->set('global', true)->set('newDocumentType', 'PIAGAM REGU')->call('save')
        ->assertHasErrors('newDocumentType');
    Livewire::test(DocumentTypes::class)->call('edit', $global->id)->set('newDocumentType', 'Piagam Global')->call('save')->assertHasNoErrors();
});

test('an issued document keeps its original type, category and hash when the master is changed', function () {
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    app(SchoolContext::class)->set($school);
    app(LetterAdministrationBootstrapService::class)->ensureForSchool($school->id);
    $catalog = app(LetterTypeCatalog::class);
    $global = $catalog->add('Piagam Temu Regu', global: true);
    $foreign = LetterType::withoutGlobalScope('school')->create([
        'school_id' => $otherSchool->id, 'code' => '05', 'name' => 'Dokumen Sekolah Luar',
    ]);
    $field = LetterField::query()->where('code', 'C')->sole();
    $document = app(ExternalDocumentRegistry::class)->register([
        'title' => 'Dokumen Temu Regu', 'type_id' => $global->id, 'field_id' => $field->id,
        'administration_type' => 'mabigus', 'security_classification' => 'Biasa', 'document_date' => now()->toDateString(),
        'recipient' => 'Regu Merah', 'award_category' => 'Juara Arsip',
    ], 'issued', str_repeat('c', 48));
    $metadata = $document->metadata;
    $checksum = $document->snapshot_checksum;

    Livewire::test(DocumentTypes::class)->set('search', 'Piagam Temu Regu')->assertSeeHtml('<td>1</td>')
        ->call('edit', $global->id)->set('newDocumentType', 'Namanya Diubah')->set('active', false)->call('save')
        ->assertHasNoErrors();
    expect($document->fresh()->metadata)->toBe($metadata)
        ->and($document->fresh()->snapshot_checksum)->toBe($checksum)
        ->and($document->fresh()->letter_type_id)->toBe($global->id);
    expect(fn () => $global->delete())->toThrow(HttpException::class, 'Jenis dokumen sudah digunakan.');

    Livewire::test(Index::class)->set('documentType', 'external:Piagam Temu Regu')->assertSee('Dokumen Temu Regu')
        ->set('search', 'Juara Arsip')->assertSee('Dokumen Temu Regu')
        ->call('openRegistry')->assertDontSee($foreign->name)->assertDontSee('Namanya Diubah')
        ->set('registry.title', 'Dokumen Baru')->set('registry.field_id', $field->id)->set('registry.recipient', 'Panitia')
        ->set('registry.type_id', $foreign->id)->call('registerExternal', 'issued')->assertHasErrors('registry.type_id')
        ->set('registry.type_id', $global->id)->call('registerExternal', 'issued')->assertHasErrors('registry.type_id');
    $this->get(route('reports.published-documents.show', $document->code))
        ->assertSee('Piagam Temu Regu')->assertSee('Juara Arsip')->assertDontSee('Namanya Diubah');
    $this->get(route('reports.verify', $document->code))
        ->assertOk()->assertSee('Piagam Temu Regu')->assertDontSee('Namanya Diubah');

    expect(fn () => LetterType::withoutGlobalScope('school')->whereKey($global->id)->delete())->toThrow(QueryException::class);
    $templateType = LetterType::query()->where('code', '03')->sole();
    expect(fn () => LetterType::withoutGlobalScope('school')->whereKey($templateType->id)->delete())->toThrow(QueryException::class);
});

test('the migration links same-school legacy types without changing archived metadata or checksums', function () {
    $migration = require database_path('migrations/2026_12_02_091832_extend_letter_types_for_document_catalog.php');
    $migration->down();
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    $type = LetterType::withoutGlobalScope('school')->create([
        'school_id' => $school->id, 'code' => '03', 'name' => 'Sertifikat Lama',
    ]);
    $metadata = ['type_id' => (string) $type->id, 'type_name' => 'Sertifikat Lama', 'award_category' => 'Peserta'];
    $checksum = str_repeat('f', 64);
    $legacy = ReportVerification::query()->create([
        'school_id' => $school->id, 'code' => str_repeat('a', 48), 'document_type' => 'external',
        'metadata' => $metadata, 'snapshot_checksum' => $checksum,
    ]);
    $mismatch = ReportVerification::query()->create([
        'school_id' => $otherSchool->id, 'code' => str_repeat('b', 48), 'document_type' => 'external',
        'metadata' => $metadata, 'snapshot_checksum' => $checksum,
    ]);

    $migration->up();

    expect($legacy->fresh()->letter_type_id)->toBe($type->id)
        ->and($legacy->fresh()->metadata)->toBe($metadata)
        ->and($legacy->fresh()->snapshot_checksum)->toBe($checksum)
        ->and($mismatch->fresh()->letter_type_id)->toBeNull()
        ->and($mismatch->fresh()->metadata)->toBe($metadata);
});

function catalogSchoolUser(School $school, array $permissions): User
{
    $user = User::factory()->create();
    $user->schoolMemberships()->create(['school_id' => $school->id, 'is_active' => true]);
    test()->actingAs($user)->withSession(['active_school_id' => $school->id]);
    app(SchoolContext::class)->set($school);
    setPermissionsTeamId($school->id);
    $user->givePermissionTo($permissions);

    return $user;
}
