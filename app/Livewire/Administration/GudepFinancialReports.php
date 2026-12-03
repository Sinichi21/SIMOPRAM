<?php

namespace App\Livewire\Administration;

use App\Exports\ReportViewExport;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\GudepCashEntry;
use App\Models\GudepFinancialReport;
use App\Models\ScoutGroup;
use App\Models\Semester;
use App\Services\ActivityHierarchyService;
use App\Services\Documents\OfficialDocumentPublisher;
use App\Services\GudepFinancialReportService;
use App\Services\ReportVerificationService;
use App\Support\SchoolContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

class GudepFinancialReports extends Component
{
    use WithPagination;

    #[Locked]
    public ?int $selectedId = null;

    public bool $creating = false;

    public ?int $gudepId = null;

    public ?int $yearId = null;

    public ?int $semesterId = null;

    public ?int $activityId = null;

    public string $kind = 'activity';

    public string $from = '';

    public string $until = '';

    public string $category = '';

    public string $fundingSource = '';

    public string $notes = '';

    public string $reason = '';

    public string $format = 'complete';

    public string $activityScope = 'self';

    public array $subactivityIds = [];

    public bool $includeParentActivity = true;

    public function mount(Request $request, GudepFinancialReportService $service): void
    {
        $schoolId = $this->schoolId();
        $this->yearId = AcademicYear::query()->where('school_id', $schoolId)->where('is_active', true)->value('id');
        $this->gudepId = ScoutGroup::query()->where('school_id', $schoolId)->orderBy('id')->value('id');
        if ($request->query->has('gudep')) {
            $this->gudepId = ScoutGroup::query()->where('school_id', $schoolId)->findOrFail($request->integer('gudep'))->id;
        }
        if ($request->query->has('activity')) {
            $activity = Activity::query()->where('school_id', $schoolId)->findOrFail($request->integer('activity'));
            $this->activityId = $activity->id;
            $this->yearId = $activity->academic_year_id;
            $this->creating = Gate::allows('gudep.finance.manage');
        }
        if ($request->query->has('report')) {
            $this->open($request->integer('report'), $service);
        }
    }

    public function updatedYearId(): void
    {
        $this->reset('activityId', 'semesterId', 'category', 'fundingSource');
    }

    public function updatedActivityId(): void
    {
        $this->reset('activityScope', 'subactivityIds', 'includeParentActivity');
    }

    private function schoolId(): int
    {
        Gate::authorize('gudep.finance.view');
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 403);

        return $schoolId;
    }

    public function createReport(GudepFinancialReportService $service): void
    {
        Gate::authorize('gudep.finance.manage');
        $schoolId = $this->schoolId();
        $data = $this->validate([
            'kind' => ['required', Rule::in(array_keys(GudepFinancialReport::KINDS))],
            'gudepId' => ['required', Rule::exists('scout_groups', 'id')->where('school_id', $schoolId)],
            'yearId' => ['required', Rule::exists('academic_years', 'id')->where('school_id', $schoolId)],
            'semesterId' => ['exclude_unless:kind,semester', 'required', Rule::exists('semesters', 'id')->where('school_id', $schoolId)->where('academic_year_id', $this->yearId)],
            'activityId' => ['exclude_unless:kind,activity', 'required', Rule::exists('activities', 'id')->where('school_id', $schoolId)->where('academic_year_id', $this->yearId)->whereNull('deleted_at')],
            'from' => ['exclude_unless:kind,month,custom', 'required', 'date_format:Y-m-d'],
            'until' => ['exclude_unless:kind,custom', 'required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'category' => ['nullable', 'string', 'max:100'],
            'fundingSource' => ['nullable', 'string', 'max:100'],
            'activityScope' => ['in:self,all,selected'],
            'subactivityIds' => ['array'],
            'subactivityIds.*' => ['integer', 'distinct'],
        ]);
        $activity = isset($data['activityId']) ? Activity::query()->where('school_id', $schoolId)->findOrFail($data['activityId']) : null;
        $children = $activity ? app(ActivityHierarchyService::class)->sources($activity, $this->activityScope, array_map('intval', $this->subactivityIds))
            ->reject(fn (Activity $source): bool => $source->id === $activity->id) : collect();
        if ($this->activityScope === 'selected' && $children->contains(fn (Activity $source): bool => $source->academic_year_id !== $activity->academic_year_id)) {
            throw ValidationException::withMessages(['subactivityIds' => 'LPJ Keuangan hanya mencakup subkegiatan pada tahun pelajaran yang sama.']);
        }
        $subactivityIds = $children->where('academic_year_id', $activity?->academic_year_id)->pluck('id')->values()->all();
        $year = AcademicYear::query()->where('school_id', $schoolId)->findOrFail($data['yearId']);
        [$from, $until] = $this->range($data, $year);
        if ($from < $year->start_date->toDateString() || $until > $year->end_date->toDateString()) {
            throw ValidationException::withMessages(['from' => 'Periode laporan harus berada dalam tahun pelajaran yang dipilih.']);
        }

        $report = DB::transaction(function () use ($schoolId, $data, $from, $until, $service, $subactivityIds): GudepFinancialReport {
            $report = GudepFinancialReport::query()->create([
                'school_id' => $schoolId, 'scout_group_id' => $data['gudepId'], 'academic_year_id' => $data['yearId'],
                'semester_id' => $data['semesterId'] ?? null, 'activity_id' => $data['activityId'] ?? null,
                'subactivity_ids' => $subactivityIds ?: null,
                'include_parent_activity' => $subactivityIds === [] || $this->includeParentActivity,
                'kind' => $data['kind'], 'starts_on' => $from, 'ends_on' => $until,
                'category' => filled($data['category']) ? trim($data['category']) : null,
                'funding_source' => filled($data['fundingSource']) ? trim($data['fundingSource']) : null,
                'status' => 'draft', 'version' => 1, 'created_by' => auth()->id(),
            ]);
            $service->record($report, 'created', 'LPJ Keuangan dibuat.');

            return $report;
        });
        $this->reset('creating');
        $this->open($report->id, $service);
    }

    /** @return array{string, string} */
    private function range(array $data, AcademicYear $year): array
    {
        if ($data['kind'] === 'month') {
            $date = Carbon::parse($data['from']);

            return [$date->copy()->startOfMonth()->toDateString(), $date->endOfMonth()->toDateString()];
        }
        if ($data['kind'] === 'custom') {
            return [$data['from'], $data['until']];
        }
        if ($data['kind'] === 'semester') {
            $semester = Semester::query()->where('school_id', $year->school_id)->where('academic_year_id', $year->id)->findOrFail($data['semesterId']);

            return [$semester->start_date->toDateString(), $semester->end_date->toDateString()];
        }

        return [$year->start_date->toDateString(), $year->end_date->toDateString()];
    }

    public function open(int $id, GudepFinancialReportService $service): void
    {
        $report = $service->reports()->findOrFail($id);
        $this->selectedId = $report->id;
        $this->notes = $report->notes ?? '';
        $this->reset('reason');
        $this->resetValidation();
    }

    public function close(): void
    {
        $this->reset('selectedId', 'notes', 'reason');
        $this->resetValidation();
    }

    public function saveNotes(GudepFinancialReportService $service): void
    {
        Gate::authorize('gudep.finance.manage');
        $data = $this->validate(['notes' => ['nullable', 'string', 'max:10000']]);
        DB::transaction(function () use ($service, $data): void {
            $report = $service->reports()->lockForUpdate()->findOrFail($this->selectedId);
            abort_unless(in_array($report->status, ['draft', 'returned'], true), 409);
            $report->update(['notes' => $data['notes']]);
            $service->record($report, 'updated', 'Catatan LPJ Keuangan disimpan.');
        });
        session()->flash('status', 'Catatan disimpan.');
    }

    public function changeStatus(string $action, GudepFinancialReportService $service): void
    {
        $data = $this->validate(['notes' => ['nullable', 'string', 'max:10000'], 'reason' => [
            in_array($action, ['return', 'revise'], true) ? 'required' : 'nullable', 'string', 'max:2000',
        ]]);
        $report = $service->changeStatus((int) $this->selectedId, $action, $action === 'submit' ? $data['notes'] : $data['reason']);
        $this->open($report->id, $service);
        session()->flash('status', 'Status LPJ diperbarui.');
    }

    public function exportPreview(GudepFinancialReportService $service): StreamedResponse
    {
        Gate::authorize('reports.export');
        $report = $service->reports()->with('scoutGroup')->findOrFail($this->selectedId);
        $snapshot = $this->displaySnapshot($report, $service);
        $data = $this->validate(['format' => ['required', Rule::in(['summary', 'complete', 'evidence'])]]);
        $format = $data['format'];
        $contentView = 'reports.pdf.administration.gudep-financial-report';
        $gudep = $report->scoutGroup;
        $images = $format === 'evidence' ? $service->evidenceImages($report, $snapshot) : [];
        $contentData = compact('report', 'snapshot', 'format', 'images');
        $pdf = Pdf::loadView('reports.pdf.administration.gudep-report-preview', compact('contentView', 'gudep', 'contentData'))->setPaper('a4');

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf->output();
        }, 'pratinjau-lpj-keuangan.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function exportExcel(GudepFinancialReportService $service): BinaryFileResponse
    {
        Gate::authorize('reports.export');
        $report = $service->reports()->findOrFail($this->selectedId);
        $snapshot = $this->displaySnapshot($report, $service);

        return Excel::download(new ReportViewExport('exports.reports.gudep-finance-data', [
            'title' => $report->title().' · '.$snapshot['starts_on'].'–'.$snapshot['ends_on'],
            'headers' => ['Komponen', 'Anggaran (Rp)', 'Realisasi (Rp)', 'Sisa (Rp)'],
            'rows' => array_map(fn (array $row) => [$row['label'], $row['budget'], $row['expense'],
                $row['budget'] === null ? null : $row['budget'] - $row['expense']], $snapshot['comparison']),
        ], 'Anggaran dan Realisasi'), "lpj-keuangan-{$report->id}.xlsx");
    }

    public function publish(GudepFinancialReportService $service, OfficialDocumentPublisher $publisher, ReportVerificationService $verification): void
    {
        Gate::authorize('reports.export');
        $document = DB::transaction(function () use ($service, $publisher, $verification) {
            $report = $service->reports()->with(['officialDocument', 'scoutGroup'])->lockForUpdate()->findOrFail($this->selectedId);
            $service->authorizeSources($report);
            abort_unless($report->status === 'approved', 409);
            if ($report->officialDocument !== null) {
                return $report->officialDocument;
            }
            $rootId = $report->root_id ?? $report->id;
            abort_if($service->reports()->where('root_id', $rootId)->where('version', '>', $report->version)->whereNotNull('report_verification_id')->exists(), 409);
            $document = $publisher->publishBlade(
                schoolId: $report->school_id,
                sourceType: GudepFinancialReport::class,
                sourceId: $rootId,
                documentType: 'gudep_financial_report',
                snapshotChecksum: $verification->contentChecksum(['version' => $report->version, 'snapshot' => $report->snapshot, 'notes' => $report->notes]),
                filename: "lpj-keuangan-{$rootId}-v{$report->version}.pdf",
                contentView: 'reports.pdf.administration.gudep-financial-report',
                contentData: ['report' => $report, 'snapshot' => $report->snapshot, 'gudep' => $report->scoutGroup, 'format' => 'evidence',
                    'images' => $service->evidenceImages($report, $report->snapshot)],
                title: $report->title(),
                metadata: ['academic_year' => $report->snapshot['academic_year'], 'security_classification' => 'Terbatas'],
            );
            $report->update(['report_verification_id' => $document->id]);
            $service->record($report, 'exported', 'Dokumen resmi LPJ Keuangan diterbitkan.');

            return $document;
        });
        $this->redirectRoute('reports.published-documents.show', ['code' => $document->code]);
    }

    private function displaySnapshot(GudepFinancialReport $report, GudepFinancialReportService $service): array
    {
        $service->authorizeSources($report);

        return in_array($report->status, ['submitted', 'approved'], true) ? $report->snapshot : $service->snapshot($report);
    }

    public function render(GudepFinancialReportService $service): View
    {
        $schoolId = $this->schoolId();
        $report = $this->selectedId === null ? null : $service->reports()->with(['activity', 'officialDocument'])->findOrFail($this->selectedId);
        $rootId = $report ? ($report->root_id ?? $report->id) : null;
        $sourceActivity = $this->creating && $this->activityId ? Activity::query()->where('school_id', $schoolId)->find($this->activityId) : null;

        return view('livewire.administration.gudep-financial-reports', [
            'report' => $report,
            'subactivities' => $sourceActivity ? app(ActivityHierarchyService::class)->accessibleChildren($sourceActivity, auth()->user())->where('academic_year_id', $sourceActivity->academic_year_id) : collect(),
            'snapshot' => $report ? $this->displaySnapshot($report, $service) : null,
            'revisions' => $report ? $service->reports()->where(fn ($query) => $query->whereKey($rootId)->orWhere('root_id', $rootId))->orderByDesc('version')->get() : collect(),
            'reports' => $report ? null : $service->reports()->with(['activity', 'scoutGroup', 'officialDocument'])->latest('id')->paginate(15),
            'groups' => $this->creating ? ScoutGroup::query()->where('school_id', $schoolId)->orderBy('name')->get() : collect(),
            'years' => $this->creating ? AcademicYear::query()->where('school_id', $schoolId)->latest('start_date')->get() : collect(),
            'semesters' => $this->creating && $this->kind === 'semester' ? Semester::query()->where('school_id', $schoolId)->where('academic_year_id', $this->yearId)->orderBy('semester_number')->get() : collect(),
            'activities' => $this->creating && $this->kind === 'activity' ? Activity::query()->where('school_id', $schoolId)->where('academic_year_id', $this->yearId)->orderBy('title')->get() : collect(),
            'categories' => $this->creating ? GudepCashEntry::query()->where('school_id', $schoolId)->where('scout_group_id', $this->gudepId)->where('academic_year_id', $this->yearId)->distinct()->orderBy('category')->pluck('category') : collect(),
            'fundingSources' => $this->creating ? GudepCashEntry::query()->where('school_id', $schoolId)->where('scout_group_id', $this->gudepId)->where('academic_year_id', $this->yearId)
                ->whereNotNull('funding_source')->distinct()->orderBy('funding_source')->pluck('funding_source') : collect(),
        ]);
    }
}
