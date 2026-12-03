<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\GudepCashEntry;
use App\Models\GudepProgramSheet;
use App\Models\GudepRkag;
use App\Models\GudepRkagRevision;
use App\Models\ScoutGroup;
use App\Support\GudepRkagCalculator;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class GudepRkagService
{
    public function __construct(private ActivityLogger $audit, private GudepWorkflowNotifications $notices) {}

    /** @return Builder<GudepRkag> */
    public function plans(): Builder
    {
        Gate::authorize('gudep.finance.view');
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 403);

        return GudepRkag::query()->where('school_id', $schoolId);
    }

    /** @return Builder<GudepProgramSheet> */
    public function programs(GudepRkag $plan): Builder
    {
        return GudepProgramSheet::query()->where('school_id', $plan->school_id)
            ->where('scout_group_id', $plan->scout_group_id)->where('academic_year_id', $plan->academic_year_id)
            ->whereIn('kind', ['annual', 'semester'])
            ->when($plan->semester_id, fn (Builder $query, int $id) => $query->where(fn (Builder $scope) => $scope->where('kind', 'annual')->orWhere('semester_id', $id)))
            ->when($plan->gudep_formation_id, fn (Builder $query, int $id) => $query->where(fn (Builder $scope) => $scope->whereNull('gudep_formation_id')->orWhere('gudep_formation_id', $id)))
            ->when($plan->scout_level_id, fn (Builder $query, int $id) => $query->where(fn (Builder $scope) => $scope->whereNull('scout_level_id')->orWhere('scout_level_id', $id)));
    }

    /** @return Builder<Activity> */
    public function activities(GudepRkag $plan): Builder
    {
        return Activity::query()->where('school_id', $plan->school_id)->where('academic_year_id', $plan->academic_year_id)
            ->when($plan->semester_id, fn (Builder $query, int $id) => $query->where('semester_id', $id));
    }

    /** @return array<int, array<string, mixed>> */
    public function programEntries(GudepRkag $plan, int $programId): array
    {
        $program = $this->programs($plan)->findOrFail($programId);
        $entries = [];

        foreach ($program->entries ?? [] as $index => $entry) {
            if (blank($entry['description'] ?? null) || (($entry['finance_type'] ?? null) === 'fundraising')) {
                continue;
            }

            $components = $entry['rkag_lines'] ?? [];
            if ($components === [] && filled($entry['amount'] ?? null)) {
                $components[] = [
                    'description' => $entry['description'], 'volume' => 1, 'unit' => 'paket',
                    'unit_price' => $entry['amount'],
                ];
            }

            $entries[] = [
                'program_id' => $program->id, 'program_key' => (string) ($entry['key'] ?? $index),
                'description' => $entry['description'], 'activity_id' => null,
                'direction' => ($entry['finance_type'] ?? null) === 'income' ? 'income' : 'expense',
                'funding_source' => null, 'category' => null, 'components' => $components,
            ];
        }

        return $entries;
    }

    /** @param array<int, array<string, mixed>> $entries */
    public function save(int $planId, int $version, array $entries, ?string $notes): void
    {
        Gate::authorize('gudep.finance.manage');
        DB::transaction(function () use ($planId, $version, $entries, $notes): void {
            $plan = $this->plans()->lockForUpdate()->findOrFail($planId);
            $revision = $plan->revisions()->latest('version')->firstOrFail();
            abort_unless($revision->version === $version && in_array($revision->status, ['draft', 'returned'], true), 409);

            $activityIds = collect($entries)->pluck('activity_id')->filter()->unique();
            abort_unless($this->activities($plan)->whereKey($activityIds->all())->count() === $activityIds->count(), 404);
            $programIds = collect($entries)->pluck('program_id')->filter()->unique();
            $originalProgramIds = collect($revision->entries)->pluck('program_id')->filter()->unique();
            $newProgramIds = $programIds->diff($originalProgramIds);
            abort_unless($this->programs($plan)->whereKey($newProgramIds->all())->count() === $newProgramIds->count(), 404);

            $totals = ['income' => 0, 'expense' => 0];
            $knownKeys = collect($revision->entries)->pluck('key')->filter()->all();
            foreach ($entries as $index => &$entry) {
                $key = $entry['key'] ?? null;
                abort_if($key && ! in_array($key, $knownKeys, true), 422);
                $entry['key'] = $key ?? (string) Str::uuid();
                try {
                    $calculation = GudepRkagCalculator::calculate($entry['components'] ?? []);
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(["entries.$index.components" => $exception->getMessage()]);
                }
                $entry['components'] = $calculation['lines'];
                $entry['amount'] = $calculation['total'];
                $allocation = array_map('intval', array_filter($entry['subactivity_allocations'] ?? []));
                if ($allocation !== []) {
                    $parent = $this->activities($plan)->find($entry['activity_id'] ?? null);
                    $children = $parent ? app(ActivityHierarchyService::class)->accessibleChildren($parent, auth()->user())
                        ->where('academic_year_id', $plan->academic_year_id)->pluck('title', 'id')->all() : [];
                    if ($entry['direction'] !== 'expense' || array_diff_key($allocation, $children) !== []
                        || array_sum($allocation) > $entry['amount']) {
                        throw ValidationException::withMessages(["entries.$index.subactivity_allocations" => 'Alokasi harus untuk subkegiatan yang dapat diakses dan totalnya tidak boleh melebihi nilai butir anggaran.']);
                    }
                    $entry['subactivity_allocations'] = $allocation;
                    $entry['subactivity_labels'] = array_intersect_key($children, $allocation);
                } else {
                    unset($entry['subactivity_allocations'], $entry['subactivity_labels']);
                }
                $totals[$entry['direction']] += $entry['amount'];
            }
            unset($entry);

            $revision->update(['entries' => $entries, 'notes' => $notes, 'planned_income' => $totals['income'], 'planned_expense' => $totals['expense']]);
            $this->record($plan, $revision, 'updated', 'Rincian RKAG disimpan.');
        });
    }

    /** @param array<string, mixed> $line @param list<int> $activityIds */
    public static function budgetForScope(array $line, array $activityIds): int
    {
        $allocations = $line['subactivity_allocations'] ?? [];
        $retained = in_array((int) ($line['activity_id'] ?? 0), $activityIds, true) ? $line['amount'] - array_sum($allocations) : 0;

        return $retained + array_sum(array_intersect_key($allocations, array_flip($activityIds)));
    }

    public function transition(int $planId, int $version, string $action, ?string $reason): GudepRkagRevision
    {
        Gate::authorize(in_array($action, ['approve', 'return'], true) ? 'gudep.finance.rkag.approve' : 'gudep.finance.manage');

        return DB::transaction(function () use ($planId, $version, $action, $reason): GudepRkagRevision {
            $plan = $this->plans()->lockForUpdate()->findOrFail($planId);
            if ($action === 'approve') {
                ScoutGroup::query()->where('school_id', $plan->school_id)->lockForUpdate()->findOrFail($plan->scout_group_id);
            }
            $revision = $plan->revisions()->latest('version')->firstOrFail();
            abort_unless($revision->version === $version, 409);

            switch ($action) {
                case 'submit':
                    abort_unless(in_array($revision->status, ['draft', 'returned'], true), 409);
                    if ($revision->entries === []) {
                        throw ValidationException::withMessages(['entries' => 'Tambahkan rencana penerimaan atau kegiatan sebelum mengajukan RKAG.']);
                    }
                    $revision->update(['status' => 'submitted', 'submitted_by' => auth()->id(), 'submitted_at' => now()]);
                    $this->record($plan, $revision, 'updated', 'RKAG diajukan.');
                    break;
                case 'return':
                    abort_unless($revision->status === 'submitted', 409);
                    $revision->update(['status' => 'returned', 'review_notes' => $reason]);
                    $this->record($plan, $revision, 'rejected', 'RKAG dikembalikan untuk perbaikan.');
                    break;
                case 'approve':
                    abort_unless($revision->status === 'submitted', 409);
                    $this->assertActivityNotBudgetedTwice($plan, $revision);
                    $this->assertRealizationCovered($plan, $revision);
                    $revision->update(['status' => 'approved', 'approved_by' => auth()->id(), 'approved_name' => auth()->user()->name, 'approved_at' => now()]);
                    $this->record($plan, $revision, 'approved', 'RKAG disetujui.');
                    break;
                case 'revise':
                    abort_unless($revision->status === 'approved', 409);
                    $revision = $plan->revisions()->create([
                        'version' => $revision->version + 1, 'status' => 'draft', 'entries' => $revision->entries,
                        'planned_income' => $revision->planned_income, 'planned_expense' => $revision->planned_expense,
                        'notes' => $revision->notes, 'reason' => $reason, 'created_by' => auth()->id(),
                    ]);
                    $this->record($plan, $revision, 'created', 'Revisi RKAG dibuat.');
                    break;
                default:
                    abort(404);
            }

            return $revision;
        });
    }

    /** @param list<int> $activityIds @return array<int, int> */
    public function realizedExpenses(GudepRkag $plan, array $activityIds): array
    {
        $totals = array_fill_keys($activityIds, 0);
        $entries = GudepCashEntry::query()->where('school_id', $plan->school_id)
            ->where('scout_group_id', $plan->scout_group_id)->where('academic_year_id', $plan->academic_year_id)
            ->whereBetween('occurred_at', [$plan->budget_year.'-01-01', $plan->budget_year.'-12-31'])
            ->where('status', 'posted')->forActivities($activityIds)
            ->where(fn (Builder $query) => $query->where(fn (Builder $original) => $original->whereNull('reversal_of_id')->where('direction', 'expense'))
                ->orWhere(fn (Builder $reversal) => $reversal->whereNotNull('reversal_of_id')->where('direction', 'income')))
            ->with('allocations')->lazyById();
        foreach ($entries as $entry) {
            $related = $entry->allocations->pluck('activity_id')->push($entry->activity_id)->filter()->unique()->intersect($activityIds);
            foreach ($related as $id) {
                $totals[$id] += $entry->amountForActivity($id) * ($entry->reversal_of_id === null ? 1 : -1);
            }
        }

        return $totals;
    }

    /** @param list<int> $activityIds */
    public function realizedExpenseForScope(GudepRkag $plan, array $activityIds): int
    {
        $budgeted = collect($plan->approvedRevision?->entries ?? [])->where('direction', 'expense')
            ->flatMap(fn (array $line): array => [(int) ($line['activity_id'] ?? 0), ...array_keys($line['subactivity_allocations'] ?? [])])
            ->intersect($activityIds)->unique()->all();
        if ($budgeted === []) {
            return 0;
        }
        $posted = GudepCashEntry::query()->where('school_id', $plan->school_id)
            ->where('scout_group_id', $plan->scout_group_id)->where('academic_year_id', $plan->academic_year_id)
            ->whereBetween('occurred_at', [$plan->budget_year.'-01-01', $plan->budget_year.'-12-31'])
            ->forActivities($activityIds)->where('status', 'posted')->with('allocations')->lazyById();
        $realized = 0;
        foreach ($posted as $entry) {
            $sign = match (true) {
                $entry->direction === 'expense' && $entry->reversal_of_id === null => 1,
                $entry->direction === 'income' && $entry->reversal_of_id !== null => -1,
                default => 0,
            };
            $remainder = in_array($entry->activity_id, $budgeted, true) ? $entry->amount - $entry->allocations->sum('amount') : 0;
            $allocated = $entry->allocations->whereIn('activity_id', $activityIds)->filter(fn ($allocation) => $allocation->gudep_rkag_id === $plan->id || ($allocation->gudep_rkag_id === null && in_array($allocation->activity_id, $budgeted, true)))
                ->sum('amount');
            $realized += ($remainder + $allocated) * $sign;
        }

        return $realized;
    }

    /** @return array<string, array{activity: int, label: string, direction: string, year: int, children: list<int>}> */
    public function approvedAllocations(int $schoolId, int $gudepId, int $yearId): array
    {
        $plans = GudepRkag::query()->where('school_id', $schoolId)->where('scout_group_id', $gudepId)
            ->where('academic_year_id', $yearId)->whereHas('approvedRevision')->with('approvedRevision')->get();
        $options = [];
        $children = Activity::query()->where('school_id', $schoolId)->where('academic_year_id', $yearId)
            ->whereNotNull('parent_activity_id')->get(['id', 'parent_activity_id'])->groupBy('parent_activity_id');
        foreach ($plans as $plan) {
            foreach ($plan->approvedRevision->entries as $entry) {
                if (empty($entry['activity_id']) || empty($entry['key'])) {
                    continue;
                }
                $options[$plan->id.':'.$entry['key']] = [
                    'activity' => (int) $entry['activity_id'], 'label' => $plan->title.' · '.$entry['description'],
                    'direction' => $entry['direction'], 'year' => $plan->budget_year,
                    'children' => $children->get($entry['activity_id'])?->modelKeys() ?? [],
                ];
            }
        }

        return $options;
    }

    /** @param array<int, array<string, mixed>> $allocations */
    public function validateCashAllocations(GudepCashEntry $entry, array $allocations): void
    {
        $planIds = collect($allocations)->pluck('gudep_rkag_id')->filter()->unique()->all();
        if ($planIds === []) {
            return;
        }
        $plans = GudepRkag::query()->where('school_id', $entry->school_id)->where('scout_group_id', $entry->scout_group_id)
            ->where('academic_year_id', $entry->academic_year_id)->where('budget_year', $entry->occurred_at->year)
            ->whereKey($planIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $parents = Activity::query()->where('school_id', $entry->school_id)->where('academic_year_id', $entry->academic_year_id)
            ->whereKey(collect($allocations)->pluck('activity_id')->unique()->all())->pluck('parent_activity_id', 'id');
        foreach ($allocations as $index => $allocation) {
            if (empty($allocation['gudep_rkag_id'])) {
                continue;
            }
            $plan = $plans->get($allocation['gudep_rkag_id']);
            $revision = $plan?->revisions()->where('status', 'approved')->latest('version')->lockForUpdate()->first();
            $line = collect($revision?->entries ?? [])->firstWhere('key', $allocation['rkag_entry_key']);
            $expected = [(int) $allocation['activity_id'], $parents->get($allocation['activity_id'])];
            if (! $line || ! in_array((int) $line['activity_id'], $expected, true) || $line['direction'] !== $entry->direction) {
                throw ValidationException::withMessages(["cashAllocations.$index.budget_key" => 'Pilih rincian RKAG disetujui untuk kegiatan, jenis, dan tahun anggaran transaksi.']);
            }
            if ((int) $line['activity_id'] !== (int) $allocation['activity_id']) {
                $parent = Activity::query()->where('school_id', $entry->school_id)->whereNull('parent_activity_id')->findOrFail($line['activity_id']);
                app(ActivityHierarchyService::class)->authorizeSources($parent, [$parent->id, (int) $allocation['activity_id']]);
            }
        }
    }

    private function assertActivityNotBudgetedTwice(GudepRkag $plan, GudepRkagRevision $revision): void
    {
        $activityKeys = fn (array $line): array => [$line['activity_id'] ?? null, ...array_keys($line['subactivity_allocations'] ?? [])];
        $activities = collect($revision->entries)->where('direction', 'expense')->flatMap($activityKeys)->filter()->unique();
        $overlap = GudepRkag::query()->where('school_id', $plan->school_id)->whereKeyNot($plan->id)
            ->where('scout_group_id', $plan->scout_group_id)->where('academic_year_id', $plan->academic_year_id)
            ->where('budget_year', $plan->budget_year)->whereHas('approvedRevision')->with('approvedRevision')->get()
            ->contains(fn (GudepRkag $existing) => collect($existing->approvedRevision->entries)->where('direction', 'expense')
                ->flatMap($activityKeys)->intersect($activities)->isNotEmpty());
        if ($overlap) {
            throw ValidationException::withMessages(['entries' => 'Gunakan satu RKAG yang disetujui per kegiatan, tahun anggaran, dan Gudep agar realisasi tidak terhitung ganda.']);
        }
    }

    private function assertRealizationCovered(GudepRkag $plan, GudepRkagRevision $revision): void
    {
        $previous = $plan->revisions()->where('status', 'approved')->latest('version')->first();
        if ($previous === null) {
            return;
        }

        $previousAllocations = collect($previous->entries)->where('direction', 'expense')->whereNotNull('activity_id')->groupBy('activity_id');
        $revisedAllocations = collect($revision->entries)->where('direction', 'expense')->whereNotNull('activity_id')->groupBy('activity_id');
        $expenses = $this->realizedExpenses($plan, $previousAllocations->keys()->all());
        foreach ($expenses as $activityId => $expense) {
            $previousAmount = $previousAllocations->get($activityId)->sum('amount');
            $revisedAmount = $revisedAllocations->get($activityId)?->sum('amount') ?? 0;
            if ($revisedAmount < $expense && $revisedAmount < $previousAmount) {
                throw ValidationException::withMessages(['entries' => 'Revisi mengurangi anggaran kegiatan hingga di bawah realisasi pengeluaran yang sudah diposting.']);
            }
        }
        $lines = collect($revision->entries)->keyBy('key');
        $postedAllocations = DB::table('gudep_cash_allocations as allocations')
            ->join('gudep_cash_entries as ledger', 'ledger.id', '=', 'allocations.gudep_cash_entry_id')
            ->where('ledger.school_id', $plan->school_id)->where('ledger.status', 'posted')
            ->where('allocations.gudep_rkag_id', $plan->id)->whereNotNull('allocations.rkag_entry_key')
            ->groupBy('allocations.rkag_entry_key')
            ->selectRaw("allocations.rkag_entry_key, SUM(CASE WHEN ledger.reversal_of_id IS NULL AND ledger.direction = 'expense' THEN allocations.amount WHEN ledger.reversal_of_id IS NOT NULL AND ledger.direction = 'income' THEN -CAST(allocations.amount AS SIGNED) ELSE 0 END) AS net")
            ->pluck('net', 'rkag_entry_key');
        foreach ($previous->entries as $entry) {
            $key = $entry['key'] ?? null;
            $expense = (int) $postedAllocations->get($key, 0);
            $new = $lines->get($key);
            if ($expense > 0 && (($new['direction'] ?? null) !== $entry['direction'] || ($new['activity_id'] ?? null) != $entry['activity_id']
                || (($new['amount'] ?? 0) < $expense && ($new['amount'] ?? 0) < $entry['amount']))) {
                throw ValidationException::withMessages(['entries' => 'Butir RKAG dengan realisasi posted hanya dapat direvisi dengan tetap mempertahankan alokasi dan batas realisasinya.']);
            }
        }
    }

    public function record(GudepRkag $plan, GudepRkagRevision $revision, string $action, string $description): void
    {
        $this->audit->record('reports', $action, $plan, new: ['status' => $revision->status, 'source_version' => $revision->version], description: $description);
        if ($action !== 'created' && in_array($revision->status, ['submitted', 'returned', 'approved'], true)
            && ($revision->status === 'submitted' || in_array($action, ['rejected', 'approved', 'exported'], true))) {
            $submitted = $revision->status === 'submitted';
            $this->notices->send($plan->school_id, $submitted ? 'gudep.finance.rkag.approve' : 'gudep.finance.manage',
                'gudep.finance.view', "rkag:{$revision->id}:{$revision->status}:$action:{$revision->submitted_at?->timestamp}", $description,
                $submitted ? null : [$revision->created_by, $revision->submitted_by]);
        }
    }
}
