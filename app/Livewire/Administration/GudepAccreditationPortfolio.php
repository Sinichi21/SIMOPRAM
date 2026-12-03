<?php

namespace App\Livewire\Administration;

use App\Models\AcademicYear;
use App\Models\GudepAccreditationEvidenceLink;
use App\Models\GudepAccreditationIndicator;
use App\Models\GudepAchievement;
use App\Models\GudepActivityReport;
use App\Models\GudepCashPeriod;
use App\Models\GudepFinancialReport;
use App\Models\GudepFormation;
use App\Models\GudepRkagRevision;
use App\Models\GudepWorkProgram;
use App\Models\ReportVerification;
use App\Models\ScoutGroup;
use App\Models\ScoutLevel;
use App\Models\ScoutUnit;
use App\Services\Documents\OfficialDocumentPublisher;
use App\Services\ReportVerificationService;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;

class GudepAccreditationPortfolio extends Component
{
    public ?int $scoutGroupId = null;

    public ?int $academicYearId = null;

    public string $indicatorCode = '';

    public string $indicatorTitle = '';

    public ?int $indicatorLevelId = null;

    public ?int $selectedIndicatorId = null;

    public string $evidenceKind = 'program';

    public ?int $evidenceSourceId = null;

    public function updatedScoutGroupId(): void
    {
        $this->reset(['selectedIndicatorId', 'evidenceSourceId']);
    }

    public function updatedAcademicYearId(): void
    {
        $this->reset(['selectedIndicatorId', 'evidenceSourceId']);
    }

    public function updatedEvidenceKind(): void
    {
        $this->evidenceSourceId = null;
    }

    public function mount(): void
    {
        abort_unless(auth()->user()?->can('gudep.view'), 403);

        $schoolId = $this->schoolId();
        $this->scoutGroupId = ScoutGroup::query()->where('school_id', $schoolId)
            ->orderBy('id')->value('id');
        $this->academicYearId = AcademicYear::query()->where('school_id', $schoolId)
            ->where('is_active', true)->value('id');
    }

    private function selectedScope(): array
    {
        $schoolId = $this->schoolId();
        $gudep = ScoutGroup::query()->where('school_id', $schoolId)
            ->findOrFail($this->scoutGroupId);
        $year = AcademicYear::query()->where('school_id', $schoolId)
            ->findOrFail($this->academicYearId);

        return [
            'school_id' => $schoolId,
            'scout_group_id' => $gudep->id,
            'academic_year_id' => $year->id,
        ];
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()?->can('gudep.manage'), 403);
    }

    public function saveIndicator(): void
    {
        $this->authorizeManage();
        $scope = $this->selectedScope();
        $data = $this->validate([
            'indicatorCode' => ['required', 'string', 'max:80', 'regex:/^[a-zA-Z0-9._-]+$/'],
            'indicatorTitle' => ['required', 'string', 'max:255'],
            'indicatorLevelId' => ['nullable', 'integer', Rule::exists('scout_levels', 'id')],
        ]);

        $code = strtoupper(trim($data['indicatorCode']));
        $levelId = $data['indicatorLevelId'] ?: null;
        $alreadyExists = GudepAccreditationIndicator::query()->where($scope)
            ->where('scout_level_id', $levelId)->where('code', $code)->exists();
        abort_if($alreadyExists, 409, 'Kode indikator sudah dipakai dalam lingkup ini.');

        GudepAccreditationIndicator::query()->create($scope + [
            'scout_level_id' => $levelId,
            'code' => $code,
            'title' => trim($data['indicatorTitle']),
            'status' => 'draft',
        ]);
        $this->reset(['indicatorCode', 'indicatorTitle', 'indicatorLevelId']);
        session()->flash('status', 'Indikator internal berhasil ditambahkan.');
    }

    private function scopedIndicator(int $id): GudepAccreditationIndicator
    {
        return GudepAccreditationIndicator::query()->where($this->selectedScope())
            ->findOrFail($id);
    }

    public function selectIndicator(int $id): void
    {
        abort_unless(auth()->user()?->can('gudep.view'), 403);
        $this->selectedIndicatorId = $this->scopedIndicator($id)->id;
        $this->evidenceSourceId = null;
    }

    private function evidenceQuery(string $kind): Builder
    {
        $scope = $this->selectedScope();

        return match ($kind) {
            'program' => GudepWorkProgram::query()->where($scope),
            'achievement' => GudepAchievement::query()->where($scope),
            'cash_period' => GudepCashPeriod::query()->where($scope),
            'document' => $this->publishedDocumentQuery($scope),
            default => abort(422, 'Jenis bukti tidak dikenal.'),
        };
    }

    private function publishedDocumentQuery(array $scope): Builder
    {
        abort_unless(auth()->user()?->can('report_verifications.view'), 403);

        return ReportVerification::query()
            ->where('school_id', $scope['school_id'])
            ->where(function (Builder $query) use ($scope): void {
                $query->where(fn (Builder $legacy) => $legacy
                    ->where('source_type', ScoutGroup::class)->where('source_id', $scope['scout_group_id'])
                    ->where('series_key', 'year-'.$scope['academic_year_id'])
                    ->whereIn('document_type', ['gudep_profile', 'gudep_members', 'gudep_cash_book', 'gudep_finance_lpj', 'gudep_development']))
                    ->orWhereIn('id', GudepFinancialReport::query()->where($scope)->whereNotNull('report_verification_id')->select('report_verification_id'))
                    ->orWhereIn('id', GudepActivityReport::query()->where('school_id', $scope['school_id'])->where('scout_group_id', $scope['scout_group_id'])
                        ->whereHas('activity', fn (Builder $activity) => $activity->where('school_id', $scope['school_id'])->where('academic_year_id', $scope['academic_year_id']))
                        ->whereNotNull('report_verification_id')->select('report_verification_id'))
                    ->orWhereIn('id', GudepRkagRevision::query()
                        ->whereHas('rkag', fn (Builder $plan) => $plan->where($scope))
                        ->whereNotNull('report_verification_id')->select('report_verification_id'));
            })
            ->whereNotNull('file_path')
            ->whereNotNull('file_sha256')
            ->whereNull('revoked_at')
            ->whereNull('superseded_by_id');
    }

    public function linkEvidence(): void
    {
        $this->authorizeManage();
        $this->validate([
            'selectedIndicatorId' => ['required', 'integer'],
            'evidenceKind' => ['required', Rule::in(['program', 'achievement', 'cash_period', 'document'])],
            'evidenceSourceId' => ['required', 'integer'],
        ]);

        DB::transaction(function (): void {
            $indicator = $this->scopedIndicator((int) $this->selectedIndicatorId);
            abort_if($indicator->status === 'reviewed', 409, 'Indikator yang sudah ditinjau terkunci.');
            $source = $this->evidenceQuery($this->evidenceKind)
                ->findOrFail($this->evidenceSourceId);
            if ($source instanceof ReportVerification) {
                abort_unless($source->publicStatus() === 'valid', 409, 'Dokumen belum valid atau sudah tidak berlaku.');
            }
            GudepAccreditationEvidenceLink::query()->firstOrCreate([
                'school_id' => $this->schoolId(),
                'indicator_id' => $indicator->id,
                'source_kind' => $this->evidenceKind,
                'source_id' => $source->id,
            ], [
                'linked_by' => auth()->id(),
            ]);
        });

        $this->evidenceSourceId = null;
        session()->flash('status', 'Bukti sumber berhasil ditautkan tanpa menyalin data.');
    }

    public function removeEvidence(int $id): void
    {
        $this->authorizeManage();
        $indicator = $this->scopedIndicator((int) $this->selectedIndicatorId);
        abort_if($indicator->status === 'reviewed', 409, 'Indikator yang sudah ditinjau terkunci.');
        GudepAccreditationEvidenceLink::query()->where('school_id', $this->schoolId())
            ->where('indicator_id', $indicator->id)->findOrFail($id)->delete();
    }

    public function markReviewed(int $id): void
    {
        $this->authorizeManage();
        DB::transaction(function () use ($id): void {
            $indicator = GudepAccreditationIndicator::query()
                ->where($this->selectedScope())->lockForUpdate()->findOrFail($id);
            abort_if($indicator->status === 'reviewed', 409);
            $links = $indicator->evidenceLinks()->get();
            abort_unless($links->isNotEmpty(), 409, 'Tautkan minimal satu bukti.');
            foreach ($links as $link) {
                $source = $this->evidenceQuery($link->source_kind)
                    ->find($link->source_id);
                abort_unless($source !== null, 409,
                    'Ada bukti yang tidak tersedia lagi pada sumber aslinya.');
                if ($source instanceof ReportVerification) {
                    abort_unless($source->publicStatus() === 'valid', 409,
                        'Dokumen belum valid atau sudah tidak berlaku.');
                }
            }
            $indicator->update([
                'status' => 'reviewed',
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);
        });
        session()->flash('status', 'Indikator ditandai sudah ditinjau secara internal.');
    }

    public function publishPortfolio(
        OfficialDocumentPublisher $publisher,
        ReportVerificationService $verifier,
    ): void {
        abort_unless(auth()->user()?->can('gudep.view')
            && auth()->user()?->can('reports.export')
            && auth()->user()?->can('report_verifications.view'), 403);

        $scope = $this->selectedScope();
        $gudep = ScoutGroup::query()->where('school_id', $scope['school_id'])
            ->findOrFail($scope['scout_group_id']);
        $year = AcademicYear::query()->where('school_id', $scope['school_id'])
            ->findOrFail($scope['academic_year_id']);
        $indicators = GudepAccreditationIndicator::query()->where($scope)
            ->with('evidenceLinks')->orderBy('code')->orderBy('id')->get();

        abort_if($indicators->isEmpty(), 409, 'Belum ada indikator yang dapat diterbitkan.');

        $levels = ScoutLevel::query()->pluck('name', 'id');
        $rows = [];
        foreach ($indicators as $indicator) {
            $references = [];
            foreach ($indicator->evidenceLinks as $link) {
                $source = $this->evidenceQuery($link->source_kind)
                    ->find($link->source_id);
                abort_unless($source !== null, 409,
                    'Ada sumber bukti yang tidak tersedia lagi.');
                if ($source instanceof ReportVerification) {
                    abort_unless($source->publicStatus() === 'valid', 409,
                        'Ada dokumen bukti yang belum valid atau sudah tidak berlaku.');
                }
                $references[] = [
                    'kind' => $link->source_kind,
                    'id' => $source->id,
                    'code' => $source instanceof ReportVerification ? $source->code : null,
                    'checksum' => $source instanceof ReportVerification ? $source->file_sha256 : null,
                ];
            }

            $rows[] = [
                'id' => $indicator->id,
                'code' => $indicator->code,
                'title' => $indicator->title,
                'level' => $indicator->scout_level_id === null
                    ? 'Seluruh Gudep' : ($levels[$indicator->scout_level_id] ?? 'Tidak diketahui'),
                'status' => $indicator->status === 'reviewed'
                    ? 'Ditinjau internal' : 'Draf',
                'reviewed_at' => $indicator->reviewed_at?->toIso8601String(),
                'references' => $references,
            ];
        }

        $document = $publisher->publishBlade(
            schoolId: $scope['school_id'],
            sourceType: ScoutGroup::class,
            sourceId: $gudep->id,
            documentType: 'gudep_accreditation_portfolio',
            seriesKey: 'year-'.$year->id,
            snapshotChecksum: $verifier->contentChecksum([
                'gudep' => $gudep->id,
                'year' => $year->id,
                'rows' => $rows,
            ]),
            filename: 'portofolio-akreditasi-'.$gudep->id.'-'.$year->id.'.pdf',
            contentView: 'reports.pdf.administration.gudep-accreditation-portfolio',
            contentData: compact('gudep', 'year', 'indicators', 'rows'),
            title: 'Portofolio Akreditasi '.$gudep->name.' '.$year->name,
            metadata: [
                'academic_year' => $year->name,
                'security_classification' => 'Terbatas',
            ],
        );

        $this->redirectRoute('reports.published-documents.show',
            ['code' => $document->code], navigate: false);
    }

    private function schoolId(): int
    {
        $id = app(SchoolContext::class)->id();
        abort_unless($id !== null, 403, 'Pilih sekolah aktif terlebih dahulu.');

        return $id;
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('gudep.view'), 403);

        $schoolId = $this->schoolId();
        $gudepOptions = ScoutGroup::query()->where('school_id', $schoolId)
            ->orderBy('name')->get();
        $years = AcademicYear::query()->where('school_id', $schoolId)
            ->orderByDesc('start_date')->get();

        $gudep = $this->scoutGroupId === null ? null
            : $gudepOptions->firstWhere('id', $this->scoutGroupId);
        $year = $this->academicYearId === null ? null
            : $years->firstWhere('id', $this->academicYearId);

        $levels = [];
        $indicators = collect();
        $evidenceOptions = collect();
        $linkedDocuments = collect();
        $selectedIndicator = null;
        $completion = ['total' => 0, 'linked' => 0, 'reviewed' => 0];
        $shared = ['programs' => 0, 'achievements' => 0, 'cash_period' => null];

        if ($gudep !== null && $year !== null) {
            $scope = [
                'school_id' => $schoolId,
                'scout_group_id' => $gudep->id,
                'academic_year_id' => $year->id,
            ];

            $levelModels = ScoutLevel::query()->get();
            foreach (['Siaga', 'Penggalang', 'Penegak', 'Pandega'] as $name) {
                $level = $levelModels->firstWhere('name', $name)
                    ?? $levelModels->firstWhere('code', strtoupper($name));

                $formationIds = $level === null ? [] : GudepFormation::query()
                    ->where($scope)->where('scout_level_id', $level->id)->pluck('id')->all();

                $levels[] = [
                    'name' => $name,
                    'id' => $level?->id,
                    'formations' => count($formationIds),
                    'units' => $level === null ? 0 : ScoutUnit::query()
                        ->where($scope)->where('scout_level_id', $level->id)->count(),
                    'programs' => empty($formationIds) ? 0 : GudepWorkProgram::query()
                        ->where($scope)->whereIn('gudep_formation_id', $formationIds)->count(),
                ];
            }

            $indicators = GudepAccreditationIndicator::query()->where($scope)
                ->with('evidenceLinks')->orderBy('code')->get();

            $completion = [
                'total' => $indicators->count(),
                'linked' => $indicators->filter(fn ($indicator) => $indicator->evidenceLinks->isNotEmpty())->count(),
                'reviewed' => $indicators->where('status', 'reviewed')->count(),
            ];

            $selectedIndicator = $indicators->firstWhere('id', $this->selectedIndicatorId);
            if ($selectedIndicator !== null && auth()->user()?->can('report_verifications.view')) {
                $documentIds = $selectedIndicator->evidenceLinks
                    ->where('source_kind', 'document')->pluck('source_id')->all();
                if ($documentIds !== []) {
                    $linkedDocuments = $this->publishedDocumentQuery($scope)
                        ->whereIn('id', $documentIds)->get()->keyBy('id');
                }
            }
            if ($selectedIndicator !== null && in_array($this->evidenceKind, ['program', 'achievement', 'cash_period', 'document'], true)) {
                $evidenceOptions = $this->evidenceQuery($this->evidenceKind)->orderBy('id')->get();
            }

            $shared = [
                'programs' => GudepWorkProgram::query()->where($scope)
                    ->whereNull('gudep_formation_id')->count(),
                'achievements' => GudepAchievement::query()->where($scope)->count(),
                'cash_period' => GudepCashPeriod::query()->where($scope)->value('status'),
            ];
        }

        return view('livewire.administration.gudep-accreditation-portfolio', compact(
            'gudepOptions', 'years', 'gudep', 'year', 'levels', 'shared',
            'indicators', 'selectedIndicator', 'evidenceOptions', 'completion', 'linkedDocuments'
        ));
    }
}
