<?php

namespace App\Livewire\Administration;

use App\Exports\ReportViewExport;
use App\Models\AcademicYear;
use App\Models\GudepFinanceBudget;
use App\Models\GudepFinancialReport;
use App\Models\GudepFormation;
use App\Models\GudepRkag as Plan;
use App\Models\ScoutGroup;
use App\Models\ScoutLevel;
use App\Models\Semester;
use App\Services\ActivityHierarchyService;
use App\Services\Documents\OfficialDocumentPublisher;
use App\Services\GudepRkagService;
use App\Services\ReportVerificationService;
use App\Support\SchoolContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GudepRkag extends Component
{
    use WithPagination;

    #[Locked]
    public ?int $planId = null;

    #[Locked]
    public ?int $version = null;

    public string $title = '';

    public ?int $scoutGroupId = null;

    public ?int $academicYearId = null;

    public ?int $semesterId = null;

    public ?int $scoutLevelId = null;

    public ?int $formationId = null;

    public ?int $budgetYear = null;

    public ?int $warningPercent = null;

    public string $search = '';

    public string $sort = 'latest';

    public ?int $filterYear = null;

    public ?int $filterGroup = null;

    public bool $creating = false;

    public ?int $programId = null;

    public ?int $programEntryIndex = null;

    public string $notes = '';

    public string $reason = '';

    /** @var array<int, array<string, mixed>> */
    public array $entries = [];

    public function mount(): void
    {
        $this->budgetYear = now()->year;
        $this->academicYearId = AcademicYear::query()->where('school_id', $this->schoolId())->where('is_active', true)->value('id');
    }

    public function updated(string $property): void
    {
        if (preg_match('/^entries\.(\d+)\.(activity_id|direction)$/D', $property, $entry)) {
            unset($this->entries[$entry[1]]['subactivity_allocations'], $this->entries[$entry[1]]['subactivity_labels']);
        }
        if (in_array($property, ['search', 'sort', 'filterYear', 'filterGroup'], true)) {
            $this->resetPage();
        }
        if (in_array($property, ['scoutGroupId', 'academicYearId', 'scoutLevelId'], true)) {
            $this->reset('formationId');
        }
        if ($property === 'academicYearId') {
            $this->reset('semesterId');
        }
        if ($property === 'programId') {
            $this->reset('programEntryIndex');
        }
    }

    private function schoolId(): int
    {
        Gate::authorize('gudep.finance.view');
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 403);

        return $schoolId;
    }

    public function createPlan(GudepRkagService $service): void
    {
        Gate::authorize('gudep.finance.manage');
        $schoolId = $this->schoolId();
        $data = $this->validate([
            'title' => ['required', 'string', 'max:200'],
            'budgetYear' => ['required', 'integer', 'between:1900,2200'],
            'warningPercent' => ['nullable', 'integer', 'between:1,100'],
            'scoutGroupId' => ['required', Rule::exists('scout_groups', 'id')->where('school_id', $schoolId)],
            'academicYearId' => ['required', Rule::exists('academic_years', 'id')->where('school_id', $schoolId)],
            'semesterId' => ['nullable', Rule::exists('semesters', 'id')->where('school_id', $schoolId)->where('academic_year_id', $this->academicYearId)],
            'scoutLevelId' => ['nullable', Rule::exists('scout_levels', 'id')],
            'formationId' => ['nullable', Rule::exists('gudep_formations', 'id')->where(fn ($query) => $query
                ->where('school_id', $schoolId)->where('scout_group_id', $this->scoutGroupId)
                ->where('academic_year_id', $this->academicYearId)
                ->when($this->scoutLevelId, fn ($scope) => $scope->where('scout_level_id', $this->scoutLevelId)))],
        ]);

        $plan = DB::transaction(function () use ($service, $schoolId, $data): Plan {
            $plan = Plan::query()->create([
                'school_id' => $schoolId, 'title' => trim($data['title']), 'budget_year' => $data['budgetYear'], 'warning_percent' => $data['warningPercent'],
                'scout_group_id' => $data['scoutGroupId'], 'academic_year_id' => $data['academicYearId'],
                'semester_id' => $data['semesterId'], 'scout_level_id' => $data['scoutLevelId'],
                'gudep_formation_id' => $data['formationId'],
            ]);
            $revision = $plan->revisions()->create([
                'version' => 1, 'status' => 'draft', 'entries' => [], 'created_by' => auth()->id(),
            ]);
            $service->record($plan, $revision, 'created', 'RKAG dibuat.');

            return $plan;
        });

        $this->reset('creating', 'title', 'warningPercent');
        $this->openPlan($plan->id, $service);
    }

    public function openPlan(int $id, GudepRkagService $service): void
    {
        $plan = $service->plans()->findOrFail($id);
        $revision = $plan->revisions()->latest('version')->firstOrFail();
        $this->reset('reason', 'programId', 'programEntryIndex');
        $this->resetValidation();
        $this->planId = $plan->id;
        $this->version = $revision->version;
        $this->entries = $revision->entries;
        $this->notes = $revision->notes ?? '';
    }

    public function closePlan(): void
    {
        $this->reset('planId', 'version', 'entries', 'notes', 'reason', 'programId', 'programEntryIndex');
    }

    public function importProgram(GudepRkagService $service): void
    {
        Gate::authorize('gudep.finance.manage');
        $plan = $service->plans()->findOrFail($this->planId);
        $entry = $service->programEntries($plan, (int) $this->programId)[$this->programEntryIndex] ?? null;
        abort_unless($entry !== null, 404);
        if (collect($this->entries)->contains(fn (array $existing) => ($existing['program_id'] ?? null) === $entry['program_id']
            && ($existing['program_key'] ?? null) === $entry['program_key'])) {
            throw ValidationException::withMessages(['programEntryIndex' => 'Butir program ini sudah dimasukkan.']);
        }
        $this->entries[] = $entry;
    }

    public function addEntry(): void
    {
        Gate::authorize('gudep.finance.manage');
        $this->entries[] = [
            'program_id' => null, 'program_key' => null, 'description' => '', 'activity_id' => null,
            'direction' => 'expense', 'funding_source' => null, 'category' => null, 'components' => [],
        ];
    }

    public function removeEntry(int $index): void
    {
        Gate::authorize('gudep.finance.manage');
        array_splice($this->entries, $index, 1);
    }

    public function addComponent(int $index): void
    {
        Gate::authorize('gudep.finance.manage');
        abort_unless(isset($this->entries[$index]), 404);
        $this->entries[$index]['components'][] = ['description' => '', 'volume' => 1, 'unit' => 'paket', 'frequency' => 1, 'unit_price' => 0];
    }

    public function removeComponent(int $index, int $component): void
    {
        Gate::authorize('gudep.finance.manage');
        abort_unless(isset($this->entries[$index]['components'][$component]), 404);
        array_splice($this->entries[$index]['components'], $component, 1);
    }

    public function save(GudepRkagService $service): void
    {
        Gate::authorize('gudep.finance.manage');
        $data = $this->validate([
            'notes' => ['nullable', 'string', 'max:3000'],
            'entries' => ['array', 'max:200'],
            'entries.*' => ['array:key,program_id,program_key,description,activity_id,direction,funding_source,category,components,amount,subactivity_allocations,subactivity_labels'],
            'entries.*.key' => ['nullable', 'uuid', 'distinct'],
            'entries.*.program_id' => ['nullable', 'integer'],
            'entries.*.program_key' => ['nullable', 'string', 'max:100'],
            'entries.*.description' => ['required', 'string', 'max:255'],
            'entries.*.activity_id' => ['nullable', 'integer'],
            'entries.*.direction' => ['required', Rule::in(['income', 'expense'])],
            'entries.*.funding_source' => ['nullable', 'string', 'max:100'],
            'entries.*.category' => ['nullable', 'string', 'max:100'],
            'entries.*.components' => ['array', 'max:30'],
            'entries.*.components.*' => ['array:description,volume,unit,frequency,unit_price,subtotal'],
            'entries.*.components.*.description' => ['required', 'string', 'max:200'],
            'entries.*.components.*.volume' => ['required', 'integer', 'min:1'],
            'entries.*.components.*.unit' => ['required', 'string', 'max:30'],
            'entries.*.components.*.frequency' => ['nullable', 'integer', 'min:1'],
            'entries.*.components.*.unit_price' => ['required', 'integer', 'min:0'],
            'entries.*.subactivity_allocations' => ['nullable', 'array'],
            'entries.*.subactivity_allocations.*' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
        ]);
        $service->save((int) $this->planId, (int) $this->version, $data['entries'], $data['notes']);
        $this->openPlan((int) $this->planId, $service);
        session()->flash('status', 'Rincian RKAG disimpan.');
    }

    public function changeStatus(string $action, GudepRkagService $service): void
    {
        $this->validate(['reason' => [in_array($action, ['return', 'revise'], true) ? 'required' : 'nullable', 'string', 'max:1000']]);
        $service->transition((int) $this->planId, (int) $this->version, $action, $this->reason);
        $this->openPlan((int) $this->planId, $service);
        session()->flash('status', 'Status RKAG diperbarui.');
    }

    public function preview(int $version, GudepRkagService $service): StreamedResponse
    {
        Gate::authorize('reports.export');
        $plan = $service->plans()->with(['scoutGroup', 'academicYear', 'semester'])->findOrFail($this->planId);
        $revision = $plan->revisions()->with('approver')->where('version', $version)->firstOrFail();
        $pdf = Pdf::loadView('reports.pdf.administration.gudep-rkag-preview', compact('plan', 'revision'))->setPaper('a4');

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf->output();
        }, 'pratinjau-rkag.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function exportExcel(int $version, GudepRkagService $service): BinaryFileResponse
    {
        Gate::authorize('reports.export');
        $plan = $service->plans()->findOrFail($this->planId);
        $revision = $plan->revisions()->where('version', $version)->firstOrFail();
        $rows = [];
        foreach ($revision->entries as $entry) {
            $prefix = [$entry['direction'] === 'income' ? 'Penerimaan' : 'Pengeluaran', $entry['description'], $entry['funding_source'], $entry['category']];
            $rows[] = [...$prefix, '', null, '', null, null, $entry['amount']];
            foreach ($entry['components'] as $line) {
                $rows[] = [...$prefix, $line['description'], $line['volume'], $line['unit'], $line['frequency'] ?? 1, $line['unit_price'], $line['subtotal']];
            }
        }

        return Excel::download(new ReportViewExport('exports.reports.gudep-finance-data', [
            'title' => $plan->title.' · Versi '.$revision->version,
            'headers' => ['Jenis', 'Rencana', 'Sumber dana', 'Kategori', 'Komponen', 'Volume', 'Satuan', 'Frekuensi', 'Harga (Rp)', 'Jumlah (Rp)'],
            'rows' => $rows,
        ], 'Rincian RKAG'), "rkag-{$plan->id}-v{$version}.xlsx");
    }

    public function publish(int $version, GudepRkagService $service, OfficialDocumentPublisher $publisher, ReportVerificationService $verification): void
    {
        Gate::authorize('reports.export');
        $document = DB::transaction(function () use ($version, $service, $publisher, $verification) {
            $plan = $service->plans()->with(['scoutGroup', 'academicYear', 'semester'])->lockForUpdate()->findOrFail($this->planId);
            $revision = $plan->revisions()->with(['approver', 'officialDocument'])->where('version', $version)->firstOrFail();
            abort_unless($revision->status === 'approved', 409);
            if ($revision->officialDocument !== null) {
                return $revision->officialDocument;
            }
            abort_if($plan->revisions()->where('version', '>', $version)->whereNotNull('report_verification_id')->exists(), 409);
            $document = $publisher->publishBlade(
                schoolId: $plan->school_id,
                sourceType: Plan::class,
                sourceId: $plan->id,
                documentType: 'gudep_rkag',
                snapshotChecksum: $verification->contentChecksum($revision->only(['version', 'entries', 'notes', 'approved_by', 'approved_at'])),
                filename: "rkag-{$plan->id}-v{$version}.pdf",
                contentView: 'reports.pdf.administration.gudep-rkag',
                contentData: ['plan' => $plan, 'revision' => $revision, 'gudep' => $plan->scoutGroup],
                title: $plan->title,
                metadata: ['academic_year' => $plan->academicYear->name, 'security_classification' => 'Terbatas'],
            );
            $revision->update(['report_verification_id' => $document->id]);
            $service->record($plan, $revision, 'exported', 'Dokumen resmi RKAG diterbitkan.');

            return $document;
        });
        $this->redirectRoute('reports.published-documents.show', ['code' => $document->code]);
    }

    public function render(GudepRkagService $service): View
    {
        $schoolId = $this->schoolId();
        $plan = $this->planId === null ? null : $service->plans()->with(['scoutGroup', 'academicYear', 'semester'])->findOrFail($this->planId);
        $revisions = $plan?->revisions()->with(['approver', 'officialDocument'])->latest('version')->get();
        $revision = $revisions?->first();
        $approved = $revisions?->firstWhere('status', 'approved');
        $linkedExpenses = collect($approved?->entries ?? [])->where('direction', 'expense')->filter(fn (array $entry) => filled($entry['activity_id']))->groupBy('activity_id');
        $activityIds = $linkedExpenses->keys()->all();
        $expenses = $plan && $activityIds !== [] ? $service->realizedExpenses($plan, $activityIds) : [];
        $reports = $plan && $activityIds !== [] ? GudepFinancialReport::query()->where('school_id', $schoolId)
            ->where('scout_group_id', $plan->scout_group_id)->where('academic_year_id', $plan->academic_year_id)->whereIn('activity_id', $activityIds)
            ->whereNull('category')->whereNull('funding_source')->latest('id')->get()->unique('activity_id')->keyBy('activity_id') : collect();
        $allowedChildren = [];
        if ($plan) {
            $entryActivities = $service->activities($plan)->whereNull('parent_activity_id')->whereKey(collect($this->entries)->pluck('activity_id')->filter()->unique()->all())->get();
            foreach ($entryActivities as $root) {
                $allowedChildren[$root->id] = app(ActivityHierarchyService::class)->accessibleChildren($root, auth()->user())->where('academic_year_id', $plan->academic_year_id);
            }
        }

        return view('livewire.administration.gudep-rkag', [
            'plan' => $plan, 'revision' => $revision, 'revisions' => $revisions, 'approved' => $approved, 'realization' => array_sum($expenses),
            'linkedExpenses' => $linkedExpenses, 'expenses' => $expenses, 'reports' => $reports,
            'allowedChildren' => $allowedChildren,
            'plans' => $plan ? null : $service->plans()->with(['scoutGroup', 'academicYear', 'semester', 'latestRevision', 'approvedRevision'])
                ->withMax(['revisions as initial_budget' => fn ($query) => $query->where('version', 1)->where('status', 'approved')], 'planned_expense')
                ->when($this->search !== '', fn ($query) => $query->whereLike('title', '%'.mb_substr($this->search, 0, 100).'%'))
                ->when($this->filterYear, fn ($query) => $query->where('budget_year', $this->filterYear))
                ->when($this->filterGroup, fn ($query) => $query->where('scout_group_id', $this->filterGroup))
                ->when($this->sort === 'title', fn ($query) => $query->orderBy('title'), fn ($query) => $query->orderByDesc('budget_year'))
                ->orderByDesc('id')->paginate(15),
            'groups' => ScoutGroup::query()->where('school_id', $schoolId)->orderBy('name')->get(),
            'years' => $this->creating ? AcademicYear::query()->where('school_id', $schoolId)->latest('start_date')->get() : collect(),
            'semesters' => $this->creating ? Semester::query()->where('school_id', $schoolId)->where('academic_year_id', $this->academicYearId)->orderBy('semester_number')->get() : collect(),
            'levels' => $this->creating ? ScoutLevel::query()->orderBy('sort_order')->get() : collect(),
            'formations' => $this->creating ? GudepFormation::query()->where('school_id', $schoolId)
                ->where('academic_year_id', $this->academicYearId)->where('scout_group_id', $this->scoutGroupId)
                ->when($this->scoutLevelId, fn ($query) => $query->where('scout_level_id', $this->scoutLevelId))->orderBy('name')->get() : collect(),
            'programs' => $plan ? $service->programs($plan)->orderBy('title')->get(['id', 'title']) : collect(),
            'programEntries' => $plan && $this->programId && $service->programs($plan)->whereKey($this->programId)->exists()
                ? $service->programEntries($plan, $this->programId) : [],
            'activities' => $plan ? $service->activities($plan)->orderByDesc('start_at')->get(['id', 'title', 'start_at']) : collect(),
            'categories' => $plan ? GudepFinanceBudget::query()->where('school_id', $schoolId)
                ->where('scout_group_id', $plan->scout_group_id)->where('academic_year_id', $plan->academic_year_id)->orderBy('category')->pluck('category') : collect(),
        ]);
    }
}
