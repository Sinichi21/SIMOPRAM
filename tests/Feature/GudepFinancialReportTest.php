<?php

use App\Livewire\Administration\GudepFinance;
use App\Livewire\Administration\GudepFinancialReports;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\GudepCashEntry;
use App\Models\GudepCashEvidence;
use App\Models\GudepCashPeriod;
use App\Models\GudepFinancialReport;
use App\Models\GudepRkag;
use App\Models\School;
use App\Models\ScoutGroup;
use App\Models\User;
use App\Services\GudepFinancialReportService;
use App\Services\GudepRkagService;
use App\Support\SchoolContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

function lpjFinanceContext(): array
{
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    setPermissionsTeamId($school->id);
    $gudep = ScoutGroup::query()->create(['school_id' => $school->id, 'name' => 'Gudep LPJ']);
    $year = AcademicYear::factory()->create([
        'school_id' => $school->id, 'name' => '2026/2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
    ]);

    return [$school, $gudep, $year];
}

test('financial report migration retries after MySQL leaves the table without its final indexes', function () {
    [$school, $gudep, $year] = lpjFinanceContext();
    $report = GudepFinancialReport::factory()->create([
        'school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id,
    ]);
    Schema::table('gudep_financial_reports', function (Blueprint $table): void {
        $table->dropIndex('gudep_lpj_school_group_year_idx');
        $table->dropUnique('gudep_lpj_supersedes_unique');
    });
    $migration = require database_path('migrations/2026_12_02_135302_create_gudep_financial_reports_table.php');

    $migration->up();
    $migration->up();

    expect(Schema::hasIndex('gudep_financial_reports', 'gudep_lpj_school_group_year_idx'))->toBeTrue()
        ->and(Schema::hasIndex('gudep_financial_reports', ['supersedes_id'], 'unique'))->toBeTrue();
    $this->assertModelExists($report);
});

test('activity finance uses one cash ledger and excludes transactions for other activities', function () {
    [$school, $gudep, $year] = lpjFinanceContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $activity = Activity::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'title' => 'Kemah Akhir Pekan']);
    $foreign = Activity::factory()->create(['school_id' => School::factory()->create()->id]);
    $base = ['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id, 'category' => 'Konsumsi', 'occurred_at' => '2026-08-10'];
    GudepCashEntry::query()->create($base + ['activity_id' => $activity->id, 'description' => 'Makan kegiatan', 'direction' => 'expense', 'amount' => 145000, 'status' => 'posted']);
    GudepCashEntry::query()->create($base + ['description' => 'Kas lain yang tidak terkait', 'direction' => 'expense', 'amount' => 300000, 'status' => 'posted']);

    Livewire::withQueryParams(['activity' => $activity->id])->test(GudepFinance::class)
        ->assertSet('cashActivityId', $activity->id)->assertSet('academicYearId', $year->id)
        ->assertSee('Kemah Akhir Pekan')->assertSee('Makan kegiatan')->assertDontSee('Kas lain yang tidak terkait');
    $this->get(route('finance.index', ['activity' => $foreign->id]))->assertNotFound();
    $this->get(route('finance.lpj', ['activity' => $foreign->id]))->assertNotFound();
});

test('parent LPJ totals selected activity shares once and records the chosen sources', function () {
    [$school, $gudep, $year] = lpjFinanceContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $attributes = ['school_id' => $school->id, 'academic_year_id' => $year->id, 'activity_type' => 'camp', 'routine_session_no' => null];
    $parent = Activity::factory()->create($attributes);
    $child = Activity::factory()->create($attributes + ['parent_activity_id' => $parent->id, 'title' => 'Sub Terpilih']);
    $other = Activity::factory()->create($attributes + ['parent_activity_id' => $parent->id, 'title' => 'Sub Lain']);
    $unrelated = Activity::factory()->create($attributes);
    $plan = GudepRkag::factory()->create(['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id]);
    $lineKey = (string) Str::uuid();
    $plan->revisions()->create(['version' => 1, 'status' => 'approved', 'entries' => [
        ['key' => $lineKey, 'activity_id' => $parent->id, 'direction' => 'expense', 'description' => 'Anggaran bersama', 'amount' => 200000],
    ]]);
    $cash = GudepCashEntry::query()->create(['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id,
        'activity_id' => $parent->id, 'category' => 'Kegiatan', 'direction' => 'expense', 'description' => 'Pembayaran induk dan sub',
        'occurred_at' => '2026-10-03', 'amount' => 100000, 'status' => 'posted']);
    $cash->allocations()->createMany([
        ['activity_id' => $child->id, 'amount' => 20000, 'gudep_rkag_id' => $plan->id, 'rkag_entry_key' => $lineKey],
        ['activity_id' => $other->id, 'amount' => 30000, 'gudep_rkag_id' => $plan->id, 'rkag_entry_key' => $lineKey],
        ['activity_id' => $unrelated->id, 'amount' => 10000],
    ]);
    $budgetService = app(GudepRkagService::class);
    $budgetService->validateCashAllocations($cash, $cash->allocations()->whereNotNull('gudep_rkag_id')->get()->toArray());
    expect($budgetService->realizedExpenseForScope($plan, [$parent->id, $child->id, $other->id]))->toBe(90000);
    $screen = Livewire::withQueryParams(['activity' => $parent->id])->test(GudepFinancialReports::class)
        ->set('activityScope', 'selected')->set('subactivityIds', [$unrelated->id])->call('createReport')->assertHasErrors('subactivityIds')
        ->set('subactivityIds', [$child->id])->call('createReport')->assertHasNoErrors()
        ->set('notes', 'Pengeluaran dicatat berdasarkan alokasi.')
        ->call('changeStatus', 'submit')->assertHasNoErrors()->call('changeStatus', 'approve')->assertHasNoErrors();
    $report = GudepFinancialReport::query()->firstOrFail();
    expect($report->snapshot['totals']['expense'])->toBe(60000)
        ->and(array_column($report->snapshot['rows'], 'id'))->toBe([$cash->id])
        ->and(array_column($report->snapshot['activity_sources'], 'id'))->toBe([$parent->id, $child->id])
        ->and($report->snapshot['comparison'][0]['budget'])->toBe(200000)
        ->and($report->snapshot['comparison'][0]['expense'])->toBe(20000);
    $child->update(['title' => 'Judul sumber berubah']);
    $screen->call('open', $report->id)->assertSee('Sub Terpilih')->assertDontSee('Judul sumber berubah');

    Livewire::withQueryParams(['activity' => $parent->id])->test(GudepFinancialReports::class)
        ->set('activityScope', 'selected')->set('subactivityIds', [$child->id])->set('includeParentActivity', false)
        ->call('createReport')->assertHasNoErrors();
    $childOnly = GudepFinancialReport::query()->latest('id')->firstOrFail();
    $draft = app(GudepFinancialReportService::class)->snapshot($childOnly);
    expect($draft['totals']['expense'])->toBe(20000)
        ->and(array_column($draft['activity_sources'], 'id'))->toBe([$child->id]);
});

test('a split cash draft keeps one ledger entry and reverses each allocated share', function () {
    [$school, $gudep, $year] = lpjFinanceContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $main = Activity::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'routine_session_no' => 1, 'title' => 'Kemah']);
    $other = Activity::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'routine_session_no' => 2, 'title' => 'Bazar']);
    $foreign = Activity::factory()->create(['school_id' => School::factory()->create()->id]);
    $budget = GudepRkag::factory()->create(['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id]);
    $lineKey = (string) Str::uuid();
    $budget->revisions()->create(['version' => 1, 'status' => 'approved', 'entries' => [
        ['key' => $lineKey, 'activity_id' => $other->id, 'direction' => 'expense', 'description' => 'Perlengkapan bazar', 'amount' => 60000, 'category' => 'Kegiatan'],
    ]]);
    $budgetKey = $budget->id.':'.$lineKey;

    $cash = Livewire::test(GudepFinance::class)
        ->set('cashDirection', 'expense')->set('cashCategory', 'Kegiatan')
        ->set('cashDate', '2026-09-02')->set('cashDescription', 'Pembayaran gabungan')->set('cashAmount', '100000')->set('cashFundingSource', 'Iuran')
        ->set('cashActivityId', $main->id)
        ->set('cashAllocations', [['activity_id' => $foreign->id, 'amount' => '40000']])
        ->call('saveCash')->assertHasErrors('cashAllocations.0.activity_id')
        ->set('cashAllocations', [['activity_id' => $other->id, 'amount' => '140000']])
        ->call('saveCash')->assertHasErrors('cashAllocations')
        ->set('cashAllocations.0.amount', '40000')->set('cashAllocations.0.budget_key', $budget->id.':'.Str::uuid())
        ->call('saveCash')->assertHasErrors('cashAllocations.0.budget_key')
        ->set('cashAllocations.0.budget_key', $budgetKey)->call('saveCash')->assertHasNoErrors();
    $entry = GudepCashEntry::query()->firstOrFail();
    expect($entry->amountForActivity($main->id))->toBe(60000)
        ->and($entry->amountForActivity($other->id))->toBe(40000)
        ->and($entry->allocations()->firstOrFail()->rkag_entry_key)->toBe($lineKey);
    $this->assertDatabaseCount('gudep_cash_entries', 1);
    $cash->call('postCash', $entry->id)->assertHasNoErrors();

    Livewire::withQueryParams(['activity' => $other->id])->test(GudepFinancialReports::class)
        ->call('createReport')->assertHasNoErrors()->assertSee('Perlengkapan bazar')->assertSee('Rp40.000')->assertDontSee('Rp100.000');
    $cash->call('selectCashForReversal', $entry->id)->set('reversalReason', 'Koreksi pembayaran penuh')
        ->call('reverseCash')->assertHasNoErrors();
    $reversal = GudepCashEntry::query()->where('reversal_of_id', $entry->id)->firstOrFail();
    expect($reversal->amountForActivity($main->id))->toBe(60000)
        ->and($reversal->amountForActivity($other->id))->toBe(40000)->and($reversal->funding_source)->toBe('Iuran');
});

test('monthly financial report distinguishes cash balance and snapshot totals and issues immutable pdf', function () {
    [$school, $gudep, $year] = lpjFinanceContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    Storage::fake('local');
    $base = ['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id];
    GudepCashPeriod::query()->create($base + ['opening_balance' => 100000, 'opening_set_at' => now(), 'status' => 'open']);
    $cash = $base + ['category' => 'Kas Gudep'];
    GudepCashEntry::query()->create($cash + ['occurred_at' => '2026-07-12', 'description' => 'Saldo masuk Juli', 'direction' => 'income', 'amount' => 30000, 'status' => 'posted']);
    GudepCashEntry::query()->create($cash + ['occurred_at' => '2026-08-12', 'description' => 'Penerimaan Agustus', 'direction' => 'income', 'amount' => 50000, 'status' => 'posted']);
    $draft = GudepCashEntry::query()->create($cash + ['occurred_at' => '2026-08-15', 'description' => 'Draf Agustus', 'direction' => 'expense', 'amount' => 10000, 'status' => 'draft']);

    $component = Livewire::test(GudepFinancialReports::class)->set('creating', true)->set('kind', 'month')->set('from', '2026-08-15')
        ->call('createReport')->assertHasNoErrors()->assertSee('Penerimaan Agustus')->assertDontSee('Saldo masuk Juli')
        ->call('changeStatus', 'submit')->assertHasErrors('notes');
    $draft->update(['status' => 'posted']);
    $component->call('changeStatus', 'submit')->assertHasErrors('notes');
    $image = UploadedFile::fake()->image('bukti.jpg', 320, 240);
    $bytes = file_get_contents($image->getPathname());
    $path = 'finance-test/bukti.jpg';
    Storage::disk('local')->put($path, $bytes);
    $evidence = GudepCashEvidence::query()->create([
        'school_id' => $school->id, 'scout_group_id' => $gudep->id, 'gudep_cash_entry_id' => $draft->id,
        'original_filename' => 'bukti.jpg', 'disk' => 'local', 'path' => $path,
        'mime_type' => 'image/jpeg', 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
    ]);
    $component->set('notes', 'Bukti fisik disimpan bendahara.')->call('changeStatus', 'submit')->assertHasNoErrors()
        ->call('changeStatus', 'approve')->assertHasNoErrors()
        ->set('format', 'evidence')
        ->call('exportPreview')->assertFileDownloaded('pratinjau-lpj-keuangan.pdf')
        ->call('exportExcel')->assertFileDownloaded('lpj-keuangan-'.GudepFinancialReport::query()->firstOrFail()->id.'.xlsx')
        ->call('publish')->assertRedirect();
    $report = GudepFinancialReport::query()->firstOrFail();
    expect($report->snapshot['opening'])->toBe(130000)
        ->and($report->snapshot['closing'])->toBe(170000)
        ->and($report->snapshot['totals'])->toBe(['income' => 50000, 'expense' => 10000])
        ->and($report->officialDocument->hasArchivedPdf())->toBeTrue();
    $service = app(GudepFinancialReportService::class);
    expect($service->evidenceImages($report, $report->snapshot)[$evidence->id])->toStartWith('data:image/jpeg;base64,');
    Storage::disk('local')->put($path, 'bukti telah berubah');
    expect($service->evidenceImages($report, $report->snapshot))->toBe([]);

    GudepCashEntry::query()->create($cash + ['occurred_at' => '2026-08-20', 'description' => 'Transaksi belakangan', 'direction' => 'expense', 'amount' => 20000, 'status' => 'posted']);
    Livewire::test(GudepFinancialReports::class)->call('open', $report->id)->assertDontSee('Transaksi belakangan')
        ->set('reason', 'Tambahkan transaksi belakangan')->call('changeStatus', 'revise')->assertHasNoErrors()
        ->assertSee('Transaksi belakangan');
    expect($report->fresh()->snapshot['closing'])->toBe(170000);
});
