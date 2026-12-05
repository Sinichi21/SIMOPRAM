<?php

namespace App\Livewire\Activities;

use App\Models\GudepActivityReport;
use App\Models\ScoutGroup;
use App\Services\ActivityHierarchyService;
use App\Services\Documents\OfficialDocumentPublisher;
use App\Services\GudepActivityReportService;
use App\Services\ReportVerificationService;
use App\Services\RichText;
use App\Support\AutosaveChanges;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GudepActivityReportEditor extends Component
{
    #[Locked]
    public int $activityId;

    #[Locked]
    public ?int $reportId = null;

    #[Locked]
    public int $sectionIndex = 0;

    public ?int $gudepId = null;

    public string $template = 'general';

    public string $role = 'organizer';

    public string $narrative = '';

    public string $sectionStatus = 'empty';

    public string $customTitle = '';

    public bool $customRequired = false;

    public string $templateName = '';

    public string $reason = '';

    public ?int $financialReportId = null;

    public string $financeException = '';

    public string $format = 'complete';

    public string $activityScope = 'self';

    public array $subactivityIds = [];

    public function mount(int $activity, GudepActivityReportService $service): void
    {
        $source = $service->activity($activity);
        $this->activityId = $activity;
        $report = $service->reports($source)->latest('id')->first();
        if ($report) {
            $this->open($report->id, $service);
        } else {
            $this->gudepId = ScoutGroup::query()->where('school_id', $source->school_id)->orderBy('id')->value('id');
            if ($source->activity_type === 'camp') {
                $this->template = 'camp';
            }
        }
    }

    public function createReport(GudepActivityReportService $service): void
    {
        Gate::authorize('activities.update');
        $activity = $service->activity($this->activityId);
        $data = $this->validate([
            'gudepId' => ['required', Rule::exists('scout_groups', 'id')->where('school_id', $activity->school_id)],
            'template' => ['required', 'string', 'max:40'],
            'role' => ['required', Rule::in(array_keys(GudepActivityReportService::ROLES))],
        ]);
        $report = DB::transaction(function () use ($activity, $data, $service): GudepActivityReport {
            $activity->newQuery()->where('school_id', $activity->school_id)->where('activity_type', '<>', 'regular')->lockForUpdate()->findOrFail($activity->id);
            $existing = $service->reports($activity)->where('scout_group_id', $data['gudepId'])->latest('version')->first();
            if ($existing) {
                return $existing;
            }

            $template = $data['role'] === 'delegate' ? 'delegation' : $data['template'];
            $templateName = null;
            if (preg_match('/^school:([1-9][0-9]*)$/D', $template, $matches)) {
                $configured = $service->templates($activity)->where('is_active', true)->find($matches[1]);
                abort_unless($configured, 404);
                $templateName = $configured->name;
                $template = 'school';
                $sections = json_decode($configured->sections, true, flags: JSON_THROW_ON_ERROR);
            } else {
                if (! array_key_exists($template, GudepActivityReportService::TEMPLATES)) {
                    throw ValidationException::withMessages(['template' => 'Pilih template LPJ yang tersedia.']);
                }
                $sections = $service->sections($template);
            }
            $report = GudepActivityReport::query()->create([
                'school_id' => $activity->school_id, 'activity_id' => $activity->id, 'scout_group_id' => $data['gudepId'],
                'template' => $template, 'template_name' => $templateName, 'role' => $data['role'], 'status' => 'draft', 'version' => 1,
                'sections' => $sections, 'created_by' => auth()->id(),
            ]);
            $report->update(['source_data' => $service->project($activity, $report), 'synced_at' => now()]);
            $service->record($report, 'created', 'LPJ Kegiatan Khusus dibuat.');

            return $report;
        });
        $this->open($report->id, $service);
    }

    public function open(int $id, GudepActivityReportService $service): void
    {
        $report = $service->reports($service->activity($this->activityId))->findOrFail($id);
        $this->reset('reason', 'customTitle', 'customRequired', 'templateName');
        $this->resetValidation();
        $this->reportId = $report->id;
        $this->financialReportId = Gate::allows('gudep.finance.view') ? $report->financial_report_id : null;
        $this->financeException = $report->finance_exception ?? '';
        $this->subactivityIds = $report->subactivity_ids ?? [];
        $this->activityScope = $this->subactivityIds ? 'selected' : 'self';
        $this->selectSection(0, $service);
    }

    public function close(): void
    {
        $this->reset('reportId', 'sectionIndex', 'customTitle', 'customRequired', 'templateName', 'narrative', 'sectionStatus', 'reason', 'financialReportId', 'financeException');
        $this->resetValidation();
    }

    public function selectSection(int $index, GudepActivityReportService $service): void
    {
        $report = $service->reports($service->activity($this->activityId))->findOrFail($this->reportId);
        $section = $report->sections[$index] ?? null;
        abort_unless($section, 404);
        $this->sectionIndex = $index;
        $this->narrative = $section['narrative'];
        $this->sectionStatus = $section['status'];
        $this->resetValidation();
    }

    #[Renderless]
    public function autosave(string $scope, int $index, array $changes, GudepActivityReportService $service): array
    {
        Gate::authorize('activities.update');
        abort_unless($this->reportId && $scope === AutosaveChanges::scope('activity-lpj', $this->reportId), 409);

        try {
            return DB::transaction(function () use ($index, $changes, $service): array {
                $report = $service->reports($service->activity($this->activityId))->lockForUpdate()->findOrFail($this->reportId);
                $service->assertDraft($report);
                $sections = $report->sections;
                $section = $sections[$index] ?? null;
                abort_unless($section, 404);
                $current = ['narrative' => $section['narrative'] ?? ''];
                ['values' => $values, 'conflicts' => $conflicts] = AutosaveChanges::compare($changes, $current, ['narrative' => RichText::rules(10000)]);
                if ($conflicts !== []) {
                    return ['conflicts' => $conflicts];
                }

                $narrative = $current['narrative'];
                if ($values !== []) {
                    $narrative = RichText::stored($values['narrative']) ?? '';
                    if ($section['status'] === 'complete' && $section['source'] === null && $narrative === '') {
                        return ['error' => 'Isi narasi untuk bagian lengkap yang tidak memiliki sumber otomatis.'];
                    }
                    if ($narrative !== $current['narrative']) {
                        $sections[$index]['narrative'] = $narrative;
                        $report->update(['sections' => $sections]);
                        $service->record($report, 'updated', 'Narasi bagian LPJ Kegiatan Khusus disimpan.');
                    }
                }
                if ($this->sectionIndex === $index) {
                    $this->narrative = $narrative;
                }

                return ['savedAt' => now()->toIso8601String(), 'values' => ['narrative' => $narrative]];
            }, 3);
        } catch (ValidationException $exception) {
            return ['error' => $exception->validator->errors()->first()];
        }
    }

    public function saveSection(GudepActivityReportService $service): void
    {
        Gate::authorize('activities.update');
        $data = $this->validate(['narrative' => RichText::rules(10000), 'sectionStatus' => ['required', Rule::in(['empty', 'filled', 'review', 'complete', 'not_applicable'])]]);
        DB::transaction(function () use ($service, $data): void {
            $report = $service->reports($service->activity($this->activityId))->lockForUpdate()->findOrFail($this->reportId);
            $service->assertDraft($report);
            $sections = $report->sections;
            $section = $sections[$this->sectionIndex] ?? null;
            abort_unless($section, 404);
            $narrative = RichText::stored($data['narrative']);
            if (($data['sectionStatus'] === 'not_applicable' && $section['required'])
                || ($data['sectionStatus'] === 'complete' && $section['source'] === null && $narrative === null)) {
                throw ValidationException::withMessages(['sectionStatus' => 'Bagian wajib harus dilengkapi. Isi narasi untuk bagian tanpa sumber otomatis.']);
            }
            $section['narrative'] = $narrative ?? '';
            $section['status'] = $data['sectionStatus'];
            $sections[$this->sectionIndex] = $section;
            $report->update(['sections' => $sections]);
            $service->record($report, 'updated', 'Bagian LPJ Kegiatan Khusus disimpan.');
        });
        $this->selectSection($this->sectionIndex, $service);
        session()->flash('status', 'Bagian disimpan.');
    }

    public function addSection(GudepActivityReportService $service): void
    {
        Gate::authorize('activities.update');
        $data = $this->validate(['customTitle' => ['required', 'string', 'max:120']]);
        $index = DB::transaction(function () use ($service, $data): int {
            $report = $service->reports($service->activity($this->activityId))->lockForUpdate()->findOrFail($this->reportId);
            $service->assertDraft($report);
            $sections = $report->sections;
            if (count($sections) >= 25) {
                throw ValidationException::withMessages(['customTitle' => 'Maksimal 25 bagian dalam satu LPJ.']);
            }
            $sections[] = ['title' => $data['customTitle'], 'required' => $this->customRequired, 'source' => null, 'narrative' => '', 'status' => 'empty'];
            $report->update(['sections' => $sections]);
            $service->record($report, 'updated', 'Bagian tambahan LPJ dibuat.');

            return array_key_last($sections);
        });
        $this->reset('customTitle', 'customRequired');
        $this->selectSection($index, $service);
    }

    public function saveTemplate(GudepActivityReportService $service): void
    {
        Gate::authorize('gudep.activity_lpj.templates.manage');
        $data = $this->validate(['templateName' => ['required', 'string', 'max:120']]);
        $activity = $service->activity($this->activityId);
        $report = $service->reports($activity)->findOrFail($this->reportId);
        $name = Str::squish($data['templateName']);
        $sections = array_map(fn (array $section): array => array_replace($section, ['narrative' => '', 'status' => 'empty']), $report->sections);
        DB::table('gudep_activity_report_templates')->upsert([[
            'school_id' => $activity->school_id, 'name_key' => mb_strtolower($name), 'name' => $name,
            'sections' => json_encode($sections, JSON_THROW_ON_ERROR), 'updated_at' => now(), 'created_at' => now(),
        ]], ['school_id', 'name_key'], ['name', 'sections', 'updated_at']);
        $service->record($report, 'updated', 'Susunan template LPJ sekolah disimpan.');
        $this->reset('templateName');
        session()->flash('status', 'Template sekolah disimpan.');
    }

    public function toggleTemplate(int $id, GudepActivityReportService $service): void
    {
        Gate::authorize('gudep.activity_lpj.templates.manage');
        abort_unless($service->templates($service->activity($this->activityId))->where('id', $id)
            ->update(['is_active' => DB::raw('NOT is_active'), 'updated_at' => now()]), 404);
    }

    public function syncSources(GudepActivityReportService $service): void
    {
        Gate::authorize('activities.update');
        $this->validate(['activityScope' => ['in:self,all,selected'], 'subactivityIds' => ['array'], 'subactivityIds.*' => ['integer', 'distinct']]);
        DB::transaction(function () use ($service): void {
            $activity = $service->activity($this->activityId);
            $report = $service->reports($activity)->lockForUpdate()->findOrFail($this->reportId);
            $service->assertDraft($report);
            $ids = app(ActivityHierarchyService::class)->sources($activity, $this->activityScope, array_map('intval', $this->subactivityIds))->modelKeys();
            $selected = array_values(array_diff($ids, [$activity->id]));
            $report->subactivity_ids = $selected ?: null;
            $report->update(['source_data' => $service->project($activity, $report), 'synced_at' => now()]);
            $service->record($report, 'updated', 'Data sumber LPJ Kegiatan Khusus diperbarui.');
        });
        session()->flash('status', 'Data sumber diperbarui. Narasi tersimpan dapat dilanjutkan.');
    }

    public function saveFinance(GudepActivityReportService $service): void
    {
        Gate::authorize('activities.update');
        $data = $this->validate(['financeException' => ['nullable', 'string', 'max:2000'], 'financialReportId' => ['nullable', 'integer']]);
        DB::transaction(function () use ($data, $service): void {
            $activity = $service->activity($this->activityId);
            $report = $service->reports($activity)->lockForUpdate()->findOrFail($this->reportId);
            $service->assertDraft($report);
            if (Gate::denies('gudep.finance.view')) {
                abort_if($data['financialReportId'] !== null || $report->financial_report_id !== null, 403);
            }
            if ($data['financialReportId'] !== null) {
                $service->financialReports($activity, $report)->findOrFail($data['financialReportId']);
            }
            $report->update([
                'financial_report_id' => $data['financialReportId'],
                'finance_exception' => $data['financialReportId'] === null ? $data['financeException'] : null,
            ]);
            $service->record($report, 'updated', 'Referensi pertanggungjawaban keuangan diperbarui.');
        });
        session()->flash('status', 'Referensi keuangan disimpan.');
    }

    public function changeStatus(string $action, GudepActivityReportService $service): void
    {
        $data = $this->validate(['reason' => [in_array($action, ['revise', 'return'], true) ? 'required' : 'nullable', 'string', 'max:2000']]);
        $report = $service->changeStatus($service->activity($this->activityId), (int) $this->reportId, $action, $data['reason']);
        $this->open($report->id, $service);
        session()->flash('status', 'Status LPJ Kegiatan Khusus diperbarui.');
    }

    public function exportPreview(GudepActivityReportService $service): StreamedResponse
    {
        Gate::authorize('reports.export');
        $activity = $service->activity($this->activityId);
        $report = $service->reports($activity)->with('scoutGroup')->findOrFail($this->reportId);
        $service->authorizeSources($activity, $report);
        $data = $this->validate(['format' => ['required', Rule::in(['summary', 'complete', 'attachments'])]]);
        $snapshot = in_array($report->status, ['submitted', 'approved'], true)
            ? $report->snapshot : ['data' => $report->source_data, 'sections' => $report->sections, 'finance' => null];
        $contentView = 'reports.pdf.administration.gudep-activity-report';
        $gudep = $report->scoutGroup;
        $contentData = ['report' => $report, 'snapshot' => $snapshot, 'format' => $data['format']];
        $pdf = Pdf::loadView('reports.pdf.administration.gudep-report-preview', compact('contentView', 'contentData', 'gudep'))->setPaper('a4');

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf->output();
        }, 'pratinjau-lpj-kegiatan.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function publish(GudepActivityReportService $service, OfficialDocumentPublisher $publisher, ReportVerificationService $verification): void
    {
        Gate::authorize('reports.export');
        $document = DB::transaction(function () use ($service, $publisher, $verification) {
            $activity = $service->activity($this->activityId);
            $report = $service->reports($activity)->with(['officialDocument', 'scoutGroup'])->lockForUpdate()->findOrFail($this->reportId);
            $service->authorizeSources($activity, $report);
            abort_unless($report->status === 'approved', 409);
            if ($report->officialDocument !== null) {
                return $report->officialDocument;
            }
            abort_if($service->reports($activity)->where('scout_group_id', $report->scout_group_id)
                ->where('version', '>', $report->version)->whereNotNull('report_verification_id')->exists(), 409);
            $document = $publisher->publishBlade(
                schoolId: $report->school_id,
                sourceType: GudepActivityReport::class,
                sourceId: $activity->id,
                documentType: 'gudep_activity_report',
                snapshotChecksum: $verification->contentChecksum(['version' => $report->version, 'snapshot' => $report->snapshot]),
                filename: "lpj-kegiatan-{$report->id}.pdf",
                contentView: 'reports.pdf.administration.gudep-activity-report',
                contentData: ['report' => $report, 'snapshot' => $report->snapshot, 'format' => 'attachments', 'gudep' => $report->scoutGroup],
                title: 'LPJ Kegiatan '.$report->snapshot['data']['identity']['title'],
                metadata: ['security_classification' => 'Terbatas'],
                seriesKey: 'gudep-'.$report->scout_group_id,
            );
            $report->update(['report_verification_id' => $document->id]);
            $service->record($report, 'exported', 'LPJ Kegiatan Khusus diterbitkan.');

            return $document;
        });
        $this->redirectRoute('reports.published-documents.show', ['code' => $document->code]);
    }

    public function render(GudepActivityReportService $service): View
    {
        $activity = $service->activity($this->activityId);
        $report = $this->reportId === null ? null : $service->reports($activity)->with(['scoutGroup', 'officialDocument'])->findOrFail($this->reportId);
        if ($report) {
            $service->authorizeSources($activity, $report);
        }

        return view('livewire.activities.gudep-activity-report-editor', [
            'activity' => $activity, 'report' => $report, 'section' => $report?->sections[$this->sectionIndex] ?? null,
            'subactivities' => app(ActivityHierarchyService::class)->accessibleChildren($activity, auth()->user()),
            'reports' => $service->reports($activity)->with('scoutGroup')->latest('id')->get(),
            'groups' => ScoutGroup::query()->where('school_id', $activity->school_id)->orderBy('name')->get(),
            'localTemplates' => $report ? collect() : $service->templates($activity)
                ->when(Gate::denies('gudep.activity_lpj.templates.manage'), fn ($query) => $query->where('is_active', true))
                ->orderBy('name')->get(['id', 'name', 'is_active']),
            'financialReports' => $report && Gate::allows('gudep.finance.view') ? $service->financialReports($activity, $report)->latest('id')->get() : collect(),
        ]);
    }
}
