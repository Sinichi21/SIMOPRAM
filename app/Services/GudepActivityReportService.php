<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\ActivityAssessment;
use App\Models\ActivityAssessmentRecap;
use App\Models\ActivityRegistration;
use App\Models\Attendance;
use App\Models\GudepActivityReport;
use App\Models\GudepCashEntry;
use App\Models\GudepFinancialReport;
use App\Models\GudepRkag;
use App\Models\GudepWorkProgram;
use App\Models\Journal;
use App\Models\ReportVerification;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class GudepActivityReportService
{
    public const TEMPLATES = [
        'general' => 'Kegiatan Umum', 'camp' => 'Perkemahan', 'scout_party' => 'Pesta Siaga',
        'delegation' => 'Delegasi atau Keikutsertaan Lomba', 'jamboree' => 'Jambore atau Pertemuan Pramuka',
        'service' => 'Bakti Masyarakat',
    ];

    public const ROLES = ['organizer' => 'Penyelenggara', 'delegate' => 'Delegasi', 'joint' => 'Kegiatan bersama'];

    public function __construct(private ActivityLogger $audit, private GudepWorkflowNotifications $notices) {}

    public function activity(int $id): Activity
    {
        Gate::authorize('reports.activities');
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 403);

        return Activity::query()->where('school_id', $schoolId)->where('activity_type', '<>', 'regular')->findOrFail($id);
    }

    /** @return Builder<GudepActivityReport> */
    public function reports(Activity $activity): Builder
    {
        return GudepActivityReport::query()->where('school_id', $activity->school_id)->where('activity_id', $activity->id);
    }

    public function authorizeSources(Activity $activity, GudepActivityReport $report): void
    {
        app(ActivityHierarchyService::class)->authorizeSources($activity, $report->subactivity_ids ?? []);
    }

    public function templates(Activity $activity): QueryBuilder
    {
        return DB::table('gudep_activity_report_templates')->where('school_id', $activity->school_id);
    }

    /** @return array<int, array{title: string, required: bool, source: ?string, narrative: string, status: string}> */
    public function sections(string $template): array
    {
        $sections = [
            ['Cover dan identitas', true, 'identity'], ['Lembar pengesahan', true, 'approval'],
            ['BAB I — Pendahuluan', true, null], ['BAB II — Perencanaan', true, 'planning'],
            ['BAB III — Pelaksanaan', true, 'execution'], ['BAB IV — Hasil dan Evaluasi', true, 'results'],
            ['BAB V — Keuangan', true, 'finance'], ['BAB VI — Penutup', true, null],
        ];
        $optional = match ($template) {
            'camp' => ['Logistik, perlengkapan, dan keselamatan', 'Jadwal harian dan pembagian regu'],
            'scout_party' => ['Barung, permainan, dan tantangan taman', 'Evaluasi keterlibatan peserta'],
            'delegation', 'jamboree' => ['Penyelenggara, dasar keikutsertaan, dan surat mandat', 'Jadwal perjalanan dan pembina pendamping'],
            'service' => ['Sasaran bakti dan manfaat bagi masyarakat'],
            default => [],
        };

        return array_map(fn (array $section): array => [
            'title' => $section[0], 'required' => $section[1], 'source' => $section[2], 'narrative' => '', 'status' => 'empty',
        ], [...$sections, ...array_map(fn ($title) => [$title, false, null], $optional), ['Lampiran', false, 'attachments']]);
    }

    /** @return array<string, mixed> */
    public function project(Activity $activity, GudepActivityReport $report): array
    {
        $schoolId = $activity->school_id;
        $selected = $report->subactivity_ids ?? [];
        $sources = app(ActivityHierarchyService::class)->sources($activity, $selected ? 'selected' : 'self', $selected);
        $ids = $sources->modelKeys();
        $participantQuery = ActivityRegistration::query()->whereIn('activity_id', $ids)->where('status', 'active')
            ->whereHas('entry', fn ($entry) => $entry->where('validation_status', 'validated')->where('status', 'active'));
        if ($report->role === 'delegate') {
            $participantQuery->where('origin_school_id', $schoolId);
        }
        $journals = Journal::query()->where('school_id', $schoolId)->whereIn('activity_id', $ids)->with(['attachments' => fn ($query) => $query
            ->where('school_id', $schoolId)->orderBy('id')->select('id', 'journal_id', 'original_name')])->orderBy('id')->get();
        $attendance = Attendance::query()->where('school_id', $schoolId)->whereIn('activity_id', $ids)
            ->when($report->role === 'delegate', fn ($query) => $query->whereIn('student_id', (clone $participantQuery)->select('student_id')->whereNotNull('student_id')))
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all();
        $subActivities = $sources->where('id', '!=', $activity->id)->sortBy('start_at')->values()
            ->map(fn (Activity $sub) => ['id' => $sub->id, 'title' => $sub->title, 'date' => $sub->start_at?->toDayDateTimeString()])->all();
        $programs = GudepWorkProgram::query()->where('school_id', $schoolId)->where('scout_group_id', $report->scout_group_id)
            ->whereIn('activity_id', $ids)->orderBy('id')->pluck('title')->all();
        $recaps = $report->role === 'delegate' ? collect() : ActivityAssessmentRecap::query()->where('school_id', $schoolId)->whereIn('activity_id', $ids)
            ->whereNotNull('snapshot')->orderBy('id')->get(['id', 'activity_id', 'name', 'snapshot'])
            ->filter(fn ($recap) => collect($recap->snapshot['forms'] ?? [])->pluck('activity_id')->filter()->diff($ids)->isEmpty());
        $results = $recaps->map(fn (ActivityAssessmentRecap $recap): array => [
            'name' => $recap->name,
            'id' => $recap->id, 'activity_id' => $recap->activity_id, 'version' => $recap->snapshot['version'] ?? 1,
            'awards' => collect($recap->snapshot['awards'] ?? [])->map(fn (array $award): array => [
                'name' => $award['name'], 'winners' => collect($award['winners'] ?? [])->pluck('name')->filter()->values()->all(),
            ])->all(),
        ])->all();
        $relatedReports = $selected ? $this->reportsBySubactivity($report, $selected) : [];
        $finance = null;
        if ($selected && Gate::allows('gudep.finance.view')) {
            $scope = ['school_id' => $schoolId, 'scout_group_id' => $report->scout_group_id, 'academic_year_id' => $activity->academic_year_id];
            $budget = GudepRkag::query()->where($scope)->whereHas('approvedRevision')->with('approvedRevision')->get()
                ->sum(fn (GudepRkag $plan): int => collect($plan->approvedRevision->entries)->where('direction', 'expense')
                    ->sum(fn (array $line): int => GudepRkagService::budgetForScope($line, $ids)));
            $posted = GudepCashEntry::query()->where($scope)->forActivities($ids)->where('status', 'posted')->with('allocations')->lazyById();
            $finance = ['budget' => $budget] + GudepFinancialReportService::totals($posted, $ids);
        }
        $forms = [];
        if ($selected && $report->role !== 'delegate' && Gate::allows('activity_assessments.view')) {
            $workspace = app(ActivityAssessmentWorkspace::class);
            $forms = ActivityAssessment::query()->where('school_id', $schoolId)->whereIn('activity_id', $ids)->where('status', 'published')
                ->orderBy('id')->get()->map(function (ActivityAssessment $form) use ($workspace): ?array {
                    $rows = collect($workspace->formRows($form));
                    if ($rows->isEmpty() || $rows->contains(fn (array $row) => $row['score'] === null)) {
                        return null;
                    }
                    $top = $rows->max('score');

                    return ['id' => $form->id, 'activity_id' => $form->activity_id, 'title' => $form->title,
                        'leaders' => $rows->where('score', $top)->pluck('name')->values()->all(), 'score' => $top];
                })->filter()->values()->all();
        }
        $documents = $selected && Gate::allows('report_verifications.view') ? ReportVerification::query()->where('school_id', $schoolId)
            ->where('registry_status', 'issued')->whereNull('revoked_at')->whereNull('superseded_by_id')
            ->where(fn (Builder $query) => $query->whereIn('metadata->assessment_recap->activity->id', $ids)
                ->orWhereIn('metadata->assessment_recap->source_activity_id', $ids))
            ->orderBy('id')->get(['id', 'title', 'code'])->map->only(['id', 'title', 'code'])->all() : [];

        return [
            'identity' => ['title' => $activity->title, 'type' => $activity->activity_type, 'location' => $activity->location,
                'start' => $activity->start_at?->format('d/m/Y H:i'), 'end' => $activity->end_at?->format('d/m/Y H:i'),
                'role' => self::ROLES[$report->role], 'gudep' => $report->scoutGroup->name],
            'planning' => ['programs' => $programs, 'subactivities' => $subActivities],
            'execution' => [
                'participants' => $participantQuery->orderBy('name')->orderBy('id')->get(['id', 'name', 'role', 'student_id', 'coach_id', 'user_id', 'identity_key', 'identifier'])
                    ->unique(fn ($member) => match (true) {
                        (bool) $member->student_id => 'student:'.$member->student_id,
                        (bool) $member->coach_id => 'coach:'.$member->coach_id,
                        (bool) $member->user_id => 'user:'.$member->user_id,
                        filled($member->identifier) && (bool) $member->identity_key => 'registration:'.$member->identity_key,
                        default => 'row:'.$member->id,
                    })->map(fn ($member) => $member->only(['name', 'role']))->values()->all(),
                'attendance' => $attendance, 'journal' => $journals->map(fn ($journal) => RichText::text($journal->activity_description))->filter()->implode("\n\n"),
            ],
            'results' => ['journal_results' => $journals->map(fn ($journal) => RichText::text($journal->result))->filter()->implode("\n\n"),
                'journal_evaluation' => $journals->map(fn ($journal) => RichText::text($journal->evaluation))->filter()->implode("\n\n"), 'recaps' => $results, 'forms' => $forms],
            'related_reports' => $relatedReports, 'finance_rollup' => $finance,
            'attachments' => [
                'activity_files' => $sources->flatMap(fn (Activity $source) => $source->attachments ?? [])->pluck('name')->filter()->values()->all(),
                'journal_files' => $journals->flatMap->attachments->map(fn ($file) => $file->only(['id', 'original_name']))->values()->all(),
                'documents' => $documents,
            ],
        ];
    }

    private function reportsBySubactivity(GudepActivityReport $report, array $activityIds): array
    {
        $scope = ['school_id' => $report->school_id, 'scout_group_id' => $report->scout_group_id, 'status' => 'approved'];
        $activities = GudepActivityReport::query()->where($scope)->whereIn('activity_id', $activityIds)->with('officialDocument')
            ->orderByDesc('version')->orderByDesc('id')->get()->unique('activity_id');
        $finances = Gate::allows('gudep.finance.view') ? GudepFinancialReport::query()->where($scope)->whereIn('activity_id', $activityIds)->whereNull('category')
            ->whereNull('funding_source')->with('officialDocument')->latest('id')->get()->unique('activity_id') : collect();

        return $activities->map(fn ($source) => ['kind' => 'LPJ Kegiatan', 'id' => $source->id, 'activity_id' => $source->activity_id,
            'version' => $source->version, 'code' => $source->officialDocument?->code])->concat(
                $finances->map(fn ($source) => ['kind' => 'LPJ Keuangan', 'id' => $source->id, 'activity_id' => $source->activity_id,
                    'version' => $source->version, 'code' => $source->officialDocument?->code]))->values()->all();
    }

    /** @return Builder<GudepFinancialReport> */
    public function financialReports(Activity $activity, GudepActivityReport $report): Builder
    {
        return GudepFinancialReport::query()->where('school_id', $activity->school_id)->where('activity_id', $activity->id)
            ->where('scout_group_id', $report->scout_group_id)->where('status', 'approved')->where('include_parent_activity', true)
            ->whereNull('category')->whereNull('funding_source');
    }

    public function changeStatus(Activity $activity, int $id, string $action, ?string $reason): GudepActivityReport
    {
        Gate::authorize(in_array($action, ['approve', 'return'], true) ? 'gudep.activity_lpj.approve' : 'activities.update');

        return DB::transaction(function () use ($activity, $id, $action, $reason): GudepActivityReport {
            $report = $this->reports($activity)->lockForUpdate()->findOrFail($id);
            $this->authorizeSources($activity, $report);
            switch ($action) {
                case 'submit':
                    $this->assertDraft($report);
                    if ($report->subactivity_ids) {
                        app(ActivityHierarchyService::class)->sources($activity, 'selected', $report->subactivity_ids);
                    }
                    if (collect($report->sections)->contains(fn (array $section) => $section['required'] && $section['status'] !== 'complete')) {
                        throw ValidationException::withMessages(['report' => 'Lengkapi semua bagian wajib sebelum mengajukan LPJ.']);
                    }
                    $finance = $this->financeSnapshot($activity, $report);
                    $report->update([
                        'status' => 'submitted', 'submitted_at' => now(), 'submitted_by' => auth()->id(),
                        'snapshot' => ['data' => $report->source_data, 'sections' => $report->sections, 'finance' => $finance],
                    ]);
                    $this->record($report, 'updated', 'LPJ Kegiatan Khusus diajukan.');
                    break;
                case 'return':
                    abort_unless($report->status === 'submitted', 409);
                    $report->update(['status' => 'returned', 'review_notes' => $reason]);
                    $this->record($report, 'rejected', 'LPJ Kegiatan Khusus dikembalikan.');
                    break;
                case 'approve':
                    abort_unless($report->status === 'submitted', 409);
                    if ($report->snapshot['finance'] != $this->financeSnapshot($activity, $report)) {
                        throw ValidationException::withMessages(['report' => 'Referensi keuangan berubah. Kembalikan LPJ untuk diajukan ulang.']);
                    }
                    $report->update(['status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now(),
                        'snapshot' => $report->snapshot + ['approver' => auth()->user()->name]]);
                    $this->record($report, 'approved', 'LPJ Kegiatan Khusus disahkan.');
                    break;
                case 'revise':
                    abort_unless($report->status === 'approved'
                        && ! $this->reports($activity)->where('scout_group_id', $report->scout_group_id)->where('version', '>', $report->version)->exists(), 409);
                    $report = GudepActivityReport::query()->create($report->only(['school_id', 'scout_group_id', 'activity_id', 'subactivity_ids', 'financial_report_id',
                        'template', 'template_name', 'role', 'sections', 'source_data', 'synced_at', 'finance_exception']) + [
                            'status' => 'draft', 'version' => $report->version + 1, 'supersedes_id' => $report->id,
                            'revision_reason' => $reason, 'created_by' => auth()->id(),
                        ]);
                    $this->record($report, 'created', 'Revisi LPJ Kegiatan Khusus dibuat.');
                    break;
                default:
                    abort(404);
            }

            return $report;
        });
    }

    private function financeSnapshot(Activity $activity, GudepActivityReport $report): ?array
    {
        $activityIds = [$activity->id, ...($report->subactivity_ids ?? [])];
        $ledger = GudepCashEntry::query()->where('school_id', $activity->school_id)->forActivities($activityIds)
            ->where('scout_group_id', $report->scout_group_id)->where('academic_year_id', $activity->academic_year_id)
            ->whereIn('status', ['draft', 'posted'])->exists();
        if ($report->financial_report_id === null) {
            if ($ledger && blank($report->finance_exception)) {
                throw ValidationException::withMessages(['report' => 'Tautkan LPJ Keuangan yang disahkan atau catat alasan pengecualian yang akan diperiksa pengesah.']);
            }

            return $report->finance_exception ? ['exception' => $report->finance_exception] : null;
        }
        $financialReport = $this->financialReports($activity, $report)->findOrFail($report->financial_report_id);
        if (collect($financialReport->subactivity_ids ?? [])->sort()->values()->all() !== collect($report->subactivity_ids ?? [])->sort()->values()->all()) {
            throw ValidationException::withMessages(['report' => 'Lingkup LPJ Keuangan harus sama dengan lingkup kegiatan dalam LPJ Kegiatan.']);
        }

        return [
            'id' => $financialReport->id, 'version' => $financialReport->version,
            'totals' => $financialReport->snapshot['totals'], 'code' => $financialReport->officialDocument?->code,
        ];
    }

    public function assertDraft(GudepActivityReport $report): void
    {
        abort_unless(in_array($report->status, ['draft', 'returned'], true), 409);
    }

    public function record(GudepActivityReport $report, string $action, string $description): void
    {
        $this->audit->record('reports', $action, $report, new: ['status' => $report->status, 'source_version' => $report->version], description: $description);
        if ($action !== 'created' && in_array($report->status, ['submitted', 'returned', 'approved'], true)
            && ($report->status === 'submitted' || in_array($action, ['rejected', 'approved', 'exported'], true))) {
            $submitted = $report->status === 'submitted';
            $this->notices->send($report->school_id, $submitted ? 'gudep.activity_lpj.approve' : 'activities.update',
                'reports.activities', "lpj-kegiatan:{$report->id}:{$report->status}:$action:{$report->submitted_at?->timestamp}", $description,
                $submitted ? null : [$report->created_by, $report->submitted_by]);
        }
    }
}
