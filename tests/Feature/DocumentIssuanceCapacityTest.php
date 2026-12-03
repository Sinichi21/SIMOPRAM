<?php

use App\Livewire\Reports\PublishedDocuments\Index;
use App\Livewire\Settings\DocumentIssuance;
use App\Models\LetterField;
use App\Models\LetterType;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\BulkDocumentRegistry;
use App\Services\DocumentIssuanceLimits;
use App\Services\DocumentRecipientCode;
use App\Services\LetterAdministrationBootstrapService;
use App\Services\LetterNumberService;
use App\Services\RegistryDocumentRevision;
use App\Support\SchoolContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->withSession(['active_school_id' => $school->id]);
    app(LetterAdministrationBootstrapService::class)->ensureForSchool($school->id);
});

function issuanceCapacityData(): array
{
    return [
        'title' => 'Piagam Uji Kapasitas',
        'type_id' => LetterType::query()->where('code', '03')->sole()->id,
        'field_id' => LetterField::query()->where('code', 'C')->sole()->id,
        'administration_type' => 'mabigus',
        'document_date' => '2026-12-01',
        'security_classification' => 'Biasa',
    ];
}

function setIssuanceCapacity(int $collective = 1000, int $individual = 500): void
{
    DB::table('document_issuance_settings')->updateOrInsert(['id' => 1], [
        'collective' => $collective, 'individual' => $individual, 'chunk_size' => 50,
    ]);
}

test('issuance applies each mode capacity without splitting its administrative batch', function (string $mode, int $count) {
    setIssuanceCapacity();
    $data = issuanceCapacityData();
    $service = app(BulkDocumentRegistry::class);
    $token = bin2hex(random_bytes(24));
    $names = implode("\r\n", array_map(fn (int $index): string => str_repeat('Nama Penerima ', 8).$index, range(1, $count)));
    $limit = $mode === 'collective' ? 1000 : 500;
    if ($count > $limit) {
        expect(fn () => $service->create($data, $mode, 'Rombongan', [], $names, $token, 'issued'))
            ->toThrow(ValidationException::class);
        $this->assertDatabaseCount('document_batches', 0);
        $this->assertDatabaseCount('report_verifications', 0);

        return;
    }

    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    memory_reset_peak_usage();
    $memory = memory_get_usage();
    $started = hrtime(true);
    $batch = $service->create($data, $mode, 'Rombongan', [], $names, $token, 'issued');
    if (getenv('SIMPRAM_CAPACITY_METRICS')) {
        fwrite(STDOUT, sprintf("\n%s/%d %.3fs, peak +%.2f MiB, %d queries\n", $mode, $count,
            (hrtime(true) - $started) / 1e9, (memory_get_peak_usage() - $memory) / 1048576, $queries));
    }
    $documents = $batch->documents()->get();
    expect($batch->status)->toBe('issued')
        ->and($documents)->toHaveCount($mode === 'collective' ? 1 : $count)
        ->and($documents->pluck('document_number')->unique())->toHaveCount($documents->count())
        ->and($documents->pluck('code')->unique())->toHaveCount($documents->count())
        ->and($documents->pluck('snapshot_checksum')->filter()->unique())->toHaveCount($documents->count());
    expect($documents->sum(fn (ReportVerification $document) => count($document->metadata['recipients'])))->toBe($count);
    expect($service->create($data, $mode, 'Rombongan', [], $names, $token, 'issued')->id)->toBe($batch->id);
    $this->assertDatabaseCount('document_batches', 1);
})->with(['collective', 'individual'])->with([1, 100, 101, 250, 500, 1000, 1001, 501]);

test('a failure after the first individual chunk rolls back all issuance and the same token can be retried', function () {
    setIssuanceCapacity();
    $service = app(BulkDocumentRegistry::class);
    $data = issuanceCapacityData();
    $token = bin2hex(random_bytes(24));
    $names = implode("\n", array_map(fn (int $index): string => 'Penerima '.$index, range(1, 51)));
    $attempts = 0;
    ReportVerification::creating(function () use (&$attempts): void {
        if (++$attempts === 51) {
            throw new RuntimeException('Simulasi kegagalan penerbitan');
        }
    });

    expect(fn () => $service->create($data, 'individual', null, [], $names, $token, 'issued'))
        ->toThrow(RuntimeException::class, 'Simulasi kegagalan penerbitan');
    $this->assertDatabaseCount('document_batches', 0);
    $this->assertDatabaseCount('report_verifications', 0);
    $batch = $service->create($data, 'individual', null, [], $names, $token, 'issued');
    expect($batch->documents()->count())->toBe(51)
        ->and($service->create($data, 'individual', null, [], $names, $token, 'issued')->id)->toBe($batch->id);
});

test('a reserved number range that collides with an existing document rolls back the batch', function () {
    $service = app(BulkDocumentRegistry::class);
    $data = issuanceCapacityData();
    $first = $service->create($data, 'individual', null, [], 'Penerima pertama', bin2hex(random_bytes(24)), 'issued');
    $issued = $first->documents()->sole();
    app(LetterNumberService::class)->setLastNumber('outgoing', $issued->school_id, 2026, 0);

    expect(fn () => $service->create($data, 'individual', null, [], "Penerima kedua\nPenerima ketiga", bin2hex(random_bytes(24)), 'issued'))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseCount('document_batches', 1);
    $this->assertDatabaseCount('report_verifications', 1);
    expect($issued->fresh()->snapshot_checksum)->toBe($issued->snapshot_checksum);
});

test('only superadmins configure the limits and the global values are validated', function () {
    expect(app(DocumentIssuanceLimits::class)->values())->toBe(['collective' => 100, 'individual' => 100, 'chunk_size' => 50]);
    $this->get(route('settings.document-issuance'))->assertOk()->assertSee('Pengaturan Sistem');
    Livewire::test(DocumentIssuance::class)
        ->set('limits.individual', 501)
        ->call('save')->assertHasErrors(['limits.individual' => 'max'])
        ->set('limits.collective', 1000)
        ->set('limits.individual', 500)
        ->set('limits.chunk_size', 35)
        ->call('save')->assertHasNoErrors();
    expect(app(DocumentIssuanceLimits::class)->values())->toBe(['collective' => 1000, 'individual' => 500, 'chunk_size' => 35]);

    $this->actingAs(User::factory()->create());
    Livewire::test(DocumentIssuance::class)->assertForbidden();
});

test('select all rejects an oversized filtered result and counts deduplicated external names', function () {
    setIssuanceCapacity(25, 1);
    Student::factory()->count(26)->create(['school_id' => app(SchoolContext::class)->id()]);
    $names = array_map(fn (int $index): string => 'Tamu '.str_pad((string) $index, 2, '0', STR_PAD_LEFT), range(1, 25));
    Livewire::test(Index::class)
        ->call('openRegistry')
        ->call('addFilteredBulkRecipients')
        ->assertHasErrors('bulkPersonIds')->assertSet('bulkPersonIds', [])
        ->set('externalInput', implode("\n", [...$names, '  tamu 01  ']))
        ->call('addExternalRecipients')
        ->assertHasNoErrors('externalInput')->assertSee('25 dari 25 penerima')
        ->assertSee('Tamu 20')->assertDontSee('Tamu 21')
        ->call('setPage', 2, 'selectedRecipientsPage')
        ->assertSee('Tamu 25')
        ->set('externalInput', 'Tamu tambahan')
        ->call('addExternalRecipients')->assertHasErrors('externalInput')
        ->assertSee('25 dari 25 penerima');
});

test('external registration counts the organization in its collective capacity', function () {
    setIssuanceCapacity(2, 1);
    $wizard = Livewire::test(Index::class)
        ->call('openRegistry')
        ->set('registry.title', 'Surat undangan')
        ->set('registry.type_id', LetterType::query()->where('code', '03')->sole()->id)
        ->set('registry.field_id', LetterField::query()->where('code', 'C')->sole()->id)
        ->set('registry.organization', 'Organisasi Tamu')
        ->set('bulkExternalNames', "Tamu Pertama\nTamu Kedua");
    $wizard->call('registerExternal', 'issued')->assertHasErrors('bulkExternalNames');
    $this->assertDatabaseCount('report_verifications', 0);
    $wizard->set('bulkExternalNames', 'Tamu Pertama')->call('registerExternal', 'issued')->assertHasNoErrors();
    expect(ReportVerification::query()->sole()->metadata['recipients'])->toHaveCount(2);
});

test('historical collective rosters remain verifiable after a lower limit and can be reduced through revision', function () {
    setIssuanceCapacity(4);
    $ids = Student::factory()->count(4)->create(['school_id' => app(SchoolContext::class)->id()])
        ->map(fn (Student $student): string => $student->person_id ? 'person:'.$student->person_id : 'student:'.$student->id)->all();
    $service = app(BulkDocumentRegistry::class);
    $batch = $service->create(issuanceCapacityData(), 'collective', 'Regu Uji', array_slice($ids, 0, 3), '', bin2hex(random_bytes(24)), 'issued');
    $document = $batch->documents()->sole();
    $checksum = $document->snapshot_checksum;
    $codes = app(DocumentRecipientCode::class);
    $originalCode = $codes->codes($document)[$ids[0]];
    setIssuanceCapacity(1);
    $revisions = app(RegistryDocumentRevision::class);
    expect(fn () => $revisions->proposeChanges($document->code, [$ids[3]], [], [], null, 'Tambah anggota', 'Perbarui daftar'))
        ->toThrow(ValidationException::class);
    $revision = $revisions->proposeChanges($document->code, [], [$ids[1]], [], null, 'Anggota mengundurkan diri', 'Perbarui daftar');
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']));
    $revisions->decide($revision->code, true);
    expect($document->fresh()->snapshot_checksum)->toBe($checksum)
        ->and($document->fresh()->metadata['recipients'])->toHaveCount(3)
        ->and($revision->fresh()->metadata['recipients'])->toHaveCount(2)
        ->and($revision->fresh()->document_number)->toBe($document->document_number)
        ->and($codes->resolve($revision, $originalCode))->toBe($ids[0]);
    $this->get(route('reports.verify', $document->code))->assertOk();
    $csv = $this->get(route('reports.published-documents.batch-export', ['batchId' => $batch->id, 'format' => 'csv', 'download' => 1]));
    $csv->assertOk()->assertDownload('batch-'.$batch->id.'.csv');
    expect($csv->streamedContent())->toContain($revision->code);
    $this->get(route('reports.published-documents.batch-export', ['batchId' => $batch->id, 'format' => 'zip', 'download' => 1]))->assertDownload('batch-'.$batch->id.'.zip');
});

test('one thousand registered recipients keep a single collective document and individual credentials', function () {
    setIssuanceCapacity();
    $schoolId = app(SchoolContext::class)->id();
    $profiles = Student::factory()->count(1000)->make(['school_id' => $schoolId])
        ->each(fn (Student $student, int $index) => $student->name = sprintf('Anggota %04d', $index + 1));
    foreach ($profiles->chunk(50) as $chunk) {
        DB::table('students')->insert($chunk->map(fn (Student $student): array => $student->getAttributes())->all());
    }
    $keys = Student::query()->where('school_id', $schoolId)->pluck('id')->map(fn (int $id): string => 'student:'.$id)->all();
    $data = issuanceCapacityData();
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    memory_reset_peak_usage();
    $memory = memory_get_usage();
    $started = hrtime(true);
    $batch = app(BulkDocumentRegistry::class)->create($data, 'collective', 'Regu Uji', $keys, '', bin2hex(random_bytes(24)), 'issued');
    if (getenv('SIMPRAM_CAPACITY_METRICS')) {
        fwrite(STDOUT, sprintf("\ncollective/1000 registered %.3fs, peak +%.2f MiB, %d queries\n",
            (hrtime(true) - $started) / 1e9, (memory_get_peak_usage() - $memory) / 1048576, $queries));
    }
    expect($queries)->toBeLessThan(80);
    $document = $batch->documents()->sole();
    if (getenv('SIMPRAM_CAPACITY_METRICS')) {
        fwrite(STDOUT, sprintf("\ncollective/1000 registered metadata %d bytes\n", strlen($document->getRawOriginal('metadata'))));
    }
    $codes = app(DocumentRecipientCode::class);
    $credentials = $codes->codes($document);
    expect($document->metadata['recipients'])->toHaveCount(1000)
        ->and($credentials)->toHaveCount(1000)
        ->and(array_unique($credentials))->toHaveCount(1000)
        ->and($codes->resolve($document, $credentials[$keys[999]]))->toBe($keys[999]);
    $this->assertDatabaseCount('document_recipient_links', 1000);
    $detail = fn (array $query = []) => route('reports.published-documents.show', ['code' => $document->code, ...$query]);
    $this->get($detail())->assertOk()->assertSee($credentials[$keys[0]])->assertDontSee($credentials[$keys[999]]);
    $this->get($detail(['tab' => 'recipients', 'recipientPage' => 40]))
        ->assertOk()->assertSee($credentials[$keys[999]])->assertDontSee($credentials[$keys[0]]);
    $csv = $this->get(route('reports.published-documents.print-data', ['code' => $document->code, 'download' => 1]));
    expect($csv->streamedContent())->toContain($credentials[$keys[999]]);
});

test('a 500-document batch downloads its full QR package through the streamed route', function () {
    setIssuanceCapacity();
    $names = implode("\n", array_map(fn (int $index): string => 'Peserta '.str_pad((string) $index, 3, '0', STR_PAD_LEFT), range(1, 500)));
    $batch = app(BulkDocumentRegistry::class)->create(issuanceCapacityData(), 'individual', null, [], $names, bin2hex(random_bytes(24)), 'issued');
    $route = route('reports.published-documents.batch-export', ['batchId' => $batch->id, 'format' => 'zip', 'download' => 1]);
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    memory_reset_peak_usage();
    $memory = memory_get_usage();
    $started = hrtime(true);
    $contents = $this->get($route)->assertOk()->assertDownload('batch-'.$batch->id.'.zip')->streamedContent();
    if (getenv('SIMPRAM_CAPACITY_METRICS')) {
        fwrite(STDOUT, sprintf("\nzip/500 %.3fs, peak +%.2f MiB, %d queries, %.2f MiB\n",
            (hrtime(true) - $started) / 1e9, (memory_get_peak_usage() - $memory) / 1048576, $queries, strlen($contents) / 1048576));
    }
    $path = tempnam(sys_get_temp_dir(), 'simpram-test-zip-');
    $archive = new ZipArchive;
    try {
        file_put_contents($path, $contents);
        expect($archive->open($path))->toBeTrue();
        $folder = 'BATCH-'.$batch->id.'/';
        expect($archive->numFiles)->toBe(extension_loaded('gd') ? 1003 : 503)
            ->and($archive->getFromName($folder.'manifest.csv'))->toContain('Peserta 500');
        $archive->close();
    } finally {
        unset($archive);
        unlink($path);
    }

    $this->withSession(['active_school_id' => School::factory()->create()->id])->get($route)->assertNotFound();
});
