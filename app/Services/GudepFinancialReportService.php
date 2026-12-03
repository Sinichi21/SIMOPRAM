<?php

namespace App\Services;

use App\Models\GudepCashEntry;
use App\Models\GudepCashEvidence;
use App\Models\GudepCashPeriod;
use App\Models\GudepFinanceBudget;
use App\Models\GudepFinancialReport;
use App\Models\GudepRkag;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class GudepFinancialReportService
{
    public function __construct(private ActivityLogger $audit, private GudepWorkflowNotifications $notices) {}

    /** @return Builder<GudepFinancialReport> */
    public function reports(): Builder
    {
        Gate::authorize('gudep.finance.view');
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 403);

        return GudepFinancialReport::query()->where('school_id', $schoolId);
    }

    public function authorizeSources(GudepFinancialReport $report): void
    {
        if ($report->subactivity_ids) {
            $activity = $report->activity()->withTrashed()->where('school_id', $report->school_id)->firstOrFail();
            app(ActivityHierarchyService::class)->authorizeSources($activity, [$activity->id, ...$report->subactivity_ids]);
        }
    }

    /** @return array{income: int, expense: int} */
    public static function totals(iterable $entries, int|array|null $activityId = null): array
    {
        $totals = ['income' => 0, 'expense' => 0];
        foreach ($entries as $entry) {
            $amount = $activityId === null ? $entry->amount : $entry->amountForActivities((array) $activityId);
            if ($entry->reversal_of_id === null) {
                $totals[$entry->direction] += $amount;
            } else {
                $totals[$entry->direction === 'income' ? 'expense' : 'income'] -= $amount;
            }
        }

        return $totals;
    }

    /** @return array<string, mixed> */
    public function snapshot(GudepFinancialReport $report): array
    {
        $report->loadMissing('scoutGroup', 'academicYear', 'activity');
        $subactivities = $report->subactivity_ids ?? [];
        abort_if($subactivities && ! $report->activity, 404);
        $sources = $subactivities ? app(ActivityHierarchyService::class)->sources($report->activity, 'selected', $subactivities) : null;
        if ($sources && $report->include_parent_activity === false) {
            $sources = $sources->reject(fn ($activity) => $activity->id === $report->activity_id);
        }
        $activityIds = $sources?->modelKeys() ?? ($report->activity_id ? [$report->activity_id] : []);
        $scope = ['school_id' => $report->school_id, 'scout_group_id' => $report->scout_group_id, 'academic_year_id' => $report->academic_year_id];
        $ledger = GudepCashEntry::query()->where($scope)
            ->when($activityIds, fn (Builder $query) => $query->forActivities($activityIds))
            ->when($report->category, fn (Builder $query, string $category) => $query->whereRaw('LOWER(TRIM(category)) = ?', [mb_strtolower($category)]))
            ->when($report->funding_source, fn (Builder $query, string $source) => $query->whereRaw('LOWER(TRIM(funding_source)) = ?', [mb_strtolower($source)]));
        $range = (clone $ledger)->whereBetween('occurred_at', [$report->starts_on->toDateString(), $report->ends_on->toDateString()]);
        $rows = (clone $range)->where('status', 'posted')->orderBy('occurred_at')->orderBy('id')
            ->with(['allocations', 'evidences' => fn ($query) => $query->where('school_id', $report->school_id)
                ->where('scout_group_id', $report->scout_group_id)->orderBy('id')])->get();
        $totals = self::totals($rows, $activityIds ?: null);
        $opening = null;
        if ($report->activity_id === null && $report->category === null && $report->funding_source === null) {
            $period = GudepCashPeriod::query()->where($scope)->first();
            if ($period?->opening_set_at !== null) {
                $carry = self::totals($ledger->where('status', 'posted')->whereDate('occurred_at', '<', $report->starts_on)->get(['amount', 'direction', 'reversal_of_id']));
                $opening = $period->opening_balance + $carry['income'] - $carry['expense'];
            }
        }

        $warnings = [];
        $missingEvidence = $rows->where('direction', 'expense')->whereNull('reversal_of_id')->filter(fn ($row) => $row->evidences->isEmpty())->count();
        if ($missingEvidence) {
            $warnings[] = "$missingEvidence pengeluaran belum memiliki bukti transaksi.";
        }
        $comparison = $this->comparison($report, $scope, $rows, $activityIds);
        if (collect($comparison)->contains(fn (array $row) => $row['budget'] !== null && $row['expense'] > $row['budget'])) {
            $warnings[] = 'Realisasi melampaui anggaran pada satu atau beberapa kategori.';
        }
        if (collect($comparison)->contains(fn (array $row) => $row['budget'] === null && $row['expense'] > 0)) {
            $warnings[] = 'Terdapat pengeluaran tanpa alokasi anggaran dalam lingkup laporan.';
        }

        return [
            ...($sources ? ['activity_sources' => $sources->map->only(['id', 'title'])->values()->all()] : []),
            'gudep' => $report->scoutGroup->name, 'academic_year' => $report->academicYear->name,
            'activity' => $report->activity?->title, 'location' => $report->activity?->location,
            'starts_on' => $report->starts_on->toDateString(), 'ends_on' => $report->ends_on->toDateString(),
            'category' => $report->category, 'funding_source' => $report->funding_source, 'totals' => $totals, 'opening' => $opening,
            'closing' => $opening === null ? null : $opening + $totals['income'] - $totals['expense'],
            'draft_count' => (clone $range)->where('status', 'draft')->count(), 'warnings' => $warnings, 'comparison' => $comparison,
            'rows' => $rows->map(fn (GudepCashEntry $entry) => [
                'id' => $entry->id, 'date' => $entry->occurred_at->toDateString(), 'direction' => $entry->direction,
                'description' => $entry->description, 'category' => $entry->category, 'funding_source' => $entry->funding_source,
                'amount' => $activityIds === [] ? $entry->amount : $entry->amountForActivities($activityIds),
                'reference' => $entry->reference_number, 'reversal_of_id' => $entry->reversal_of_id,
                'evidence' => $entry->evidences->map->only(['id', 'original_filename', 'sha256'])->all(),
            ])->all(),
        ];
    }

    private function comparison(GudepFinancialReport $report, array $scope, Collection $rows, array $activityIds): array
    {
        if ($report->activity_id !== null) {
            $plans = GudepRkag::query()->where($scope)->whereBetween('budget_year', [$report->starts_on->year, $report->ends_on->year])
                ->whereHas('approvedRevision')->with('approvedRevision')->get()
                ->flatMap(fn (GudepRkag $plan) => collect($plan->approvedRevision->entries)
                    ->where('direction', 'expense')->filter(fn (array $line) => ! empty($line['key']))
                    ->filter(fn (array $line) => in_array((int) ($line['activity_id'] ?? 0), $activityIds, true) || array_intersect(array_keys($line['subactivity_allocations'] ?? []), $activityIds) !== [])
                    ->when($report->category, fn ($lines) => $lines->filter(fn ($line) => strcasecmp($line['category'] ?? '', $report->category) === 0))
                    ->when($report->funding_source, fn ($lines) => $lines->filter(fn ($line) => strcasecmp($line['funding_source'] ?? '', $report->funding_source) === 0))
                    ->mapWithKeys(fn (array $line) => [$plan->id.':'.$line['key'] => [
                        'label' => $line['description'].' · '.$plan->budget_year,
                        'budget' => GudepRkagService::budgetForScope($line, $activityIds), 'expense' => 0,
                    ]]))->all();
            $remaining = 0;
            foreach ($rows as $entry) {
                $sign = match (true) {
                    $entry->direction === 'expense' && $entry->reversal_of_id === null => 1,
                    $entry->direction === 'income' && $entry->reversal_of_id !== null => -1,
                    default => 0,
                };
                $expense = $entry->amountForActivities($activityIds) * $sign;
                foreach ($entry->allocations->whereIn('activity_id', $activityIds) as $allocation) {
                    $key = $allocation->gudep_rkag_id.':'.$allocation->rkag_entry_key;
                    if (isset($plans[$key])) {
                        $value = $allocation->amount * $sign;
                        $plans[$key]['expense'] += $value;
                        $expense -= $value;
                    }
                }
                $remaining += $expense;
            }
            if ($remaining !== 0) {
                $plans[] = ['label' => 'Pengeluaran tanpa rincian RKAG', 'budget' => null, 'expense' => $remaining];
            }

            return array_values($plans);
        }

        $budgets = $this->periodBudgets($report, $scope);
        $byCategory = $rows->groupBy(fn (GudepCashEntry $entry) => mb_strtolower(trim($entry->category)))
            ->map(fn ($entries) => ['label' => $entries->first()->category, 'expense' => self::totals($entries)['expense']]);

        return $budgets->map(fn (array $budget) => [
            'label' => $budget['label'], 'budget' => $budget['amount'], 'expense' => $byCategory->get($budget['key'])['expense'] ?? 0,
        ])->concat($byCategory->except($budgets->pluck('key')->all())->filter(fn (array $row) => $row['expense'] !== 0)
            ->map(fn (array $row) => ['label' => $row['label'], 'budget' => null, 'expense' => $row['expense']]))->values()->all();
    }

    private function periodBudgets(GudepFinancialReport $report, array $scope): Collection
    {
        if ($report->kind !== 'year' || $report->funding_source !== null) {
            return collect();
        }

        return GudepFinanceBudget::query()->where($scope)
            ->when($report->category, fn ($query, string $category) => $query->whereRaw('LOWER(TRIM(category)) = ?', [mb_strtolower($category)]))
            ->orderBy('category')->get()
            ->map(fn (GudepFinanceBudget $budget) => [
                'key' => mb_strtolower(trim($budget->category)), 'label' => $budget->category, 'amount' => $budget->allocated_amount,
            ]);
    }

    public function changeStatus(int $id, string $action, ?string $notes): GudepFinancialReport
    {
        Gate::authorize(in_array($action, ['approve', 'return'], true) ? 'gudep.finance.lpj.approve' : 'gudep.finance.manage');

        return DB::transaction(function () use ($id, $action, $notes): GudepFinancialReport {
            $report = $this->reports()->lockForUpdate()->findOrFail($id);
            $this->authorizeSources($report);
            switch ($action) {
                case 'submit':
                    abort_unless(in_array($report->status, ['draft', 'returned'], true), 409);
                    $snapshot = $this->snapshot($report);
                    if ($snapshot['draft_count'] > 0) {
                        throw ValidationException::withMessages(['notes' => 'Selesaikan transaksi draf dalam lingkup laporan sebelum mengajukan LPJ.']);
                    }
                    if (($snapshot['warnings'] !== [] || $snapshot['rows'] === []) && blank($notes)) {
                        throw ValidationException::withMessages(['notes' => 'Catat penjelasan atas peringatan atau pernyataan kegiatan tanpa transaksi.']);
                    }
                    $report->update(['status' => 'submitted', 'snapshot' => $snapshot, 'notes' => $notes, 'submitted_by' => auth()->id(), 'submitted_at' => now()]);
                    $this->record($report, 'updated', 'LPJ Keuangan diajukan.');
                    break;
                case 'return':
                    abort_unless($report->status === 'submitted', 409);
                    $report->update(['status' => 'returned', 'review_notes' => $notes]);
                    $this->record($report, 'rejected', 'LPJ Keuangan dikembalikan.');
                    break;
                case 'approve':
                    abort_unless($report->status === 'submitted', 409);
                    if ($report->snapshot != $this->snapshot($report)) {
                        throw ValidationException::withMessages(['notes' => 'Data sumber berubah. Kembalikan LPJ untuk diperiksa dan diajukan kembali.']);
                    }
                    $report->update([
                        'status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now(),
                        'snapshot' => $report->snapshot + ['approver' => auth()->user()->name],
                    ]);
                    $this->record($report, 'approved', 'LPJ Keuangan disahkan.');
                    break;
                case 'revise':
                    abort_unless($report->status === 'approved' && ! $this->reports()->where('supersedes_id', $report->id)->exists(), 409);
                    $report = GudepFinancialReport::query()->create($report->only([
                        'school_id', 'scout_group_id', 'academic_year_id', 'semester_id', 'activity_id', 'subactivity_ids', 'include_parent_activity', 'kind', 'starts_on', 'ends_on', 'category', 'funding_source', 'notes',
                    ]) + [
                        'root_id' => $report->root_id ?? $report->id, 'supersedes_id' => $report->id,
                        'version' => $report->version + 1, 'status' => 'draft', 'revision_reason' => $notes, 'created_by' => auth()->id(),
                    ]);
                    $this->record($report, 'created', 'Revisi LPJ Keuangan dibuat.');
                    break;
                default:
                    abort(404);
            }

            return $report;
        });
    }

    /** @return array<int, string> */
    public function evidenceImages(GudepFinancialReport $report, array $snapshot): array
    {
        if (! function_exists('imagecreatefromstring')) {
            return [];
        }
        $selected = collect($snapshot['rows'])->pluck('evidence')->collapse()->keyBy('id');
        $files = GudepCashEvidence::query()->where('school_id', $report->school_id)->where('scout_group_id', $report->scout_group_id)
            ->whereKey($selected->keys()->all())->where('disk', 'local')->whereIn('mime_type', ['image/jpeg', 'image/png'])
            ->where('size_bytes', '<=', 5_000_000)->orderBy('id')->limit(30)->get();
        $storage = Storage::disk('local');
        $images = [];
        foreach ($files as $file) {
            if (! $storage->exists($file->path) || $storage->size($file->path) > 5_000_000) {
                continue;
            }
            $bytes = $storage->get($file->path);
            if (! is_string($bytes) || ! hash_equals($selected[$file->id]['sha256'], hash('sha256', $bytes))) {
                continue;
            }
            $size = @getimagesizefromstring($bytes);
            if ($size === false || $size[0] * $size[1] > 16_000_000 || ! in_array($size['mime'], ['image/jpeg', 'image/png'], true)) {
                continue;
            }
            $image = @imagecreatefromstring($bytes);
            if ($image === false) {
                continue;
            }
            $width = min(1200, $size[0]);
            $scaled = imagescale($image, $width);
            if ($scaled === false) {
                continue;
            }
            ob_start();
            imagejpeg($scaled, quality: 78);
            $jpeg = ob_get_clean();
            if (is_string($jpeg)) {
                $images[$file->id] = 'data:image/jpeg;base64,'.base64_encode($jpeg);
            }
        }

        return $images;
    }

    public function record(GudepFinancialReport $report, string $action, string $description): void
    {
        $this->audit->record('reports', $action, $report, new: ['status' => $report->status, 'source_version' => $report->version], description: $description);
        if ($action !== 'created' && in_array($report->status, ['submitted', 'returned', 'approved'], true)
            && ($report->status === 'submitted' || in_array($action, ['rejected', 'approved', 'exported'], true))) {
            $submitted = $report->status === 'submitted';
            $this->notices->send($report->school_id, $submitted ? 'gudep.finance.lpj.approve' : 'gudep.finance.manage',
                'gudep.finance.view', "lpj-keuangan:{$report->id}:{$report->status}:$action:{$report->submitted_at?->timestamp}", $description,
                $submitted ? null : [$report->created_by, $report->submitted_by]);
        }
    }
}
