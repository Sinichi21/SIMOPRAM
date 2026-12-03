<?php

namespace App\Livewire\Assessments\Activities;

use App\Models\Activity;
use App\Models\ActivityAssessmentRecap;
use App\Models\ReportVerification;
use App\Models\User;
use App\Services\ActivityAssessmentWorkspace;
use App\Services\BulkDocumentRegistry;
use App\Services\DocumentIssuanceLimits;
use App\Services\PublicAssessmentService;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Workspace extends Component
{
    use WithPagination;

    #[Locked]
    public int $activityId;

    #[Locked]
    public bool $global = false;

    #[Locked]
    public ?int $recapId = null;

    public string $tab = 'forms';

    public string $formScope = 'all';

    public array $disqualified = [];

    public array $selectedPublications = [];

    public array $publicationSettings = [];

    public array $publicationPreview = [];

    public ?int $duplicateId = null;

    public string $duplicateTitle = '';

    public bool $copyInformation = true;

    public bool $copyCriteria = true;

    public bool $copyRoster = true;

    public ?int $rosterSource = null;

    public ?int $rosterDestination = null;

    public ?int $importFormId = null;

    public array $entryIds = [];

    public bool $editing = false;

    public string $name = '';

    public string $description = '';

    public string $method = 'mean';

    public string $missing = 'complete';

    public array $selectedForms = [];

    public array $weights = [];

    public array $priority = [];

    public array $mapping = [];

    public array $manual = [];

    public string $tieReason = '';

    public array $awards = [];

    public bool $allowMultiple = true;

    public string $reason = '';

    public string $search = '';

    public string $resultFilter = '';

    public string $sort = 'rank';

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'resultFilter', 'sort'], true)) {
            $this->resetPage('recapPage');
        }
    }

    public function mount(int $activityId, bool $global = false): void
    {
        $this->activityId = $activityId;
        $this->global = $global;
        $this->activity();
    }

    private function activity(string $permission = 'view'): Activity
    {
        return app(ActivityAssessmentWorkspace::class)->activity($this->activityId, $this->global, $permission);
    }

    public function duplicate(ActivityAssessmentWorkspace $service): void
    {
        $activity = $this->activity('create');
        $this->validate(['duplicateId' => ['required', 'integer'], 'duplicateTitle' => ['required', 'string', 'max:200']]);
        $service->duplicate($activity, $this->duplicateId, trim($this->duplicateTitle), $this->copyInformation, $this->copyCriteria, $this->copyRoster);
        $this->reset('duplicateId', 'duplicateTitle');
    }

    public function copyParticipants(ActivityAssessmentWorkspace $service): void
    {
        $activity = $this->activity('update');
        $this->validate(['rosterSource' => ['required', 'integer'], 'rosterDestination' => ['required', 'integer']]);
        $service->copyParticipants($activity, $this->rosterSource, $this->rosterDestination);
        $this->reset('rosterSource', 'rosterDestination');
    }

    public function archive(int $id, ActivityAssessmentWorkspace $service): void
    {
        $service->archive($this->activity('update'), $id);
    }

    public function selectImportForm(int $id): void
    {
        app(ActivityAssessmentWorkspace::class)->forms($this->activity('update'))->findOrFail($id);
        $this->importFormId = $id;
        $this->entryIds = [];
    }

    public function importParticipants(ActivityAssessmentWorkspace $service): void
    {
        $this->validate(['importFormId' => ['required', 'integer'], 'entryIds.*' => ['integer', 'distinct']]);
        $service->importParticipants($this->activity('update'), $this->importFormId, $this->entryIds);
        $this->reset('importFormId', 'entryIds');
    }

    public function publishForm(int $id, bool $published, ActivityAssessmentWorkspace $service, PublicAssessmentService $publication): void
    {
        $publication->setPublished($service->forms($this->activity('publish'))->whereNull('archived_at')->findOrFail($id), $published);
    }

    public function newRecap(): void
    {
        $this->activity('create');
        $this->reset('recapId', 'name', 'description', 'method', 'missing', 'selectedForms', 'weights', 'priority', 'mapping', 'manual', 'tieReason', 'awards', 'allowMultiple', 'disqualified');
        $this->editing = true;
        $this->tab = 'recaps';
    }

    public function selectRecap(int $id): void
    {
        $service = app(ActivityAssessmentWorkspace::class);
        $activity = $this->activity();
        $recap = $service->recaps($activity)->findOrFail($id);
        $service->checkRecapSources($activity, $recap);
        $this->recapId = $recap->id;
        $this->editing = false;
        $this->reset('search', 'resultFilter', 'reason');
        $this->resetPage('recapPage');
    }

    public function editRecap(ActivityAssessmentWorkspace $service): void
    {
        $recap = $service->recaps($this->activity('update'))->whereNull('snapshot')->findOrFail($this->recapId);
        $config = $recap->configuration;
        $this->name = $recap->name;
        $this->description = $recap->description ?? '';
        $this->method = $config['method'];
        $this->missing = $config['missing'];
        $this->selectedForms = array_map('strval', array_keys($config['forms']));
        $this->weights = $config['forms'];
        $this->priority = array_flip($config['priority'] ?? []);
        $this->priority = array_map(fn (int $position): int => $position + 1, $this->priority);
        $this->mapping = $config['mapping'] ?? [];
        $this->manual = $config['manual'] ?? [];
        $this->tieReason = $config['tie_reason'] ?? '';
        $this->awards = $config['awards'] ?? [];
        $this->allowMultiple = $config['allow_multiple'] ?? true;
        $this->disqualified = $config['disqualified'] ?? [];
        $this->editing = true;
    }

    public function addAward(): void
    {
        $this->activity($this->recapId ? 'update' : 'create');
        $this->awards[] = ['name' => '', 'count' => 1, 'form' => '', 'criterion' => '', 'recipients' => []];
    }

    public function removeAward(int $index): void
    {
        $this->activity($this->recapId ? 'update' : 'create');
        unset($this->awards[$index]);
        $this->awards = array_values($this->awards);
    }

    public function saveRecap(ActivityAssessmentWorkspace $service): void
    {
        $activity = $this->activity($this->recapId ? 'update' : 'create');
        $this->validate([
            'name' => ['required', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:5000'],
            'method' => ['in:mean,weighted'], 'missing' => ['in:complete,available'],
            'selectedForms' => ['required', 'array', 'min:1'], 'selectedForms.*' => ['integer', 'distinct'],
            'weights.*' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'priority.*' => ['nullable', 'integer', 'min:1'], 'mapping.*' => ['nullable', 'integer'],
            'manual.*' => ['nullable', 'integer', 'min:1'], 'tieReason' => ['nullable', 'string', 'max:2000'],
            'awards.*.name' => ['required', 'string', 'max:200'], 'awards.*.count' => ['required', 'integer', 'min:1'],
            'awards.*.form' => ['nullable', 'integer'], 'awards.*.criterion' => ['nullable', 'integer'],
            'awards.*.recipients' => ['array'], 'awards.*.recipients.*' => ['string'],
            'disqualified' => ['array'], 'disqualified.*' => ['string', 'distinct'],
        ]);
        $configuration = $this->configuration();
        $priorities = array_intersect_key(array_filter($this->priority), array_flip($this->selectedForms));
        if (count($priorities) !== count(array_unique(array_map('intval', $priorities)))) {
            throw ValidationException::withMessages(['workspace' => 'Urutan pemecah seri harus berbeda untuk setiap form prioritas.']);
        }
        if ($configuration['manual'] !== [] && mb_strlen(trim($this->tieReason)) < 5) {
            throw ValidationException::withMessages(['tieReason' => 'Jelaskan alasan penetapan urutan seri.']);
        }
        $recap = DB::transaction(function () use ($service, $activity, $configuration): ActivityAssessmentRecap {
            $source = $service->sourceForms($activity)->with('criteria')->whereKey($this->selectedForms)->get()->keyBy('id');
            foreach ($configuration['awards'] as $award) {
                if ((! empty($award['form']) && ! $source->has($award['form']))
                    || (! empty($award['criterion']) && ! $source->get($award['form'])?->criteria->contains('id', $award['criterion']))) {
                    throw ValidationException::withMessages(['workspace' => 'Sumber penghargaan harus berasal dari form dan kriteria yang dipilih.']);
                }
            }
            $preview = $service->calculate($activity, $configuration);
            $keys = array_column($preview['rows'], 'key');
            if (array_diff(array_keys($configuration['manual']), $keys)
                || collect($configuration['awards'])->contains(fn (array $award): bool => array_diff($award['recipients'] ?? [], $keys) !== [])) {
                throw ValidationException::withMessages(['workspace' => 'Identitas penetapan manual tidak ditemukan dalam rekap.']);
            }
            $recap = $this->recapId ? $service->recaps($activity)->whereNull('snapshot')->lockForUpdate()->findOrFail($this->recapId)
                : new ActivityAssessmentRecap(['activity_id' => $activity->id, 'school_id' => $activity->school_id]);
            $recap->fill(['name' => trim($this->name), 'description' => trim($this->description) ?: null, 'configuration' => $configuration])->save();
            $service->audit($recap, 'recap_saved', ['tie_reason' => $configuration['tie_reason']]);

            return $recap;
        });
        $this->selectRecap($recap->id);
    }

    private function configuration(): array
    {
        $priority = array_intersect_key(array_filter($this->priority), array_flip($this->selectedForms));
        asort($priority, SORT_NUMERIC);

        return ['forms' => collect($this->selectedForms)->mapWithKeys(fn ($id): array => [(int) $id => (float) ($this->weights[$id] ?? 0)])->all(),
            'method' => $this->method, 'missing' => $this->missing, 'priority' => array_keys($priority),
            'mapping' => array_filter($this->mapping), 'manual' => array_filter($this->manual), 'tie_reason' => trim($this->tieReason),
            'allow_multiple' => $this->allowMultiple, 'awards' => array_values($this->awards), 'disqualified' => $this->disqualified];
    }

    public function finalize(ActivityAssessmentWorkspace $service): void
    {
        abort_if($this->recapId === null, 404);
        $service->finalize($this->activity('publish'), $this->recapId);
    }

    public function reopen(ActivityAssessmentWorkspace $service): void
    {
        abort_if($this->recapId === null, 404);
        $this->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        $service->reopen($this->activity('publish'), $this->recapId, $this->reason);
        $this->reset('reason');
    }

    public function publishRecap(bool $publish, ActivityAssessmentWorkspace $service): void
    {
        $activity = $this->activity('publish');
        app(PublicAssessmentService::class)->setRecapPublished($activity, $service->recaps($activity)->findOrFail($this->recapId), 'recap', $publish);
    }

    private function publicationItem(Activity $activity, string $reference): array
    {
        abort_unless(preg_match('/^(form|recap|awards):([1-9][0-9]*)$/D', $reference, $match) === 1, 404);
        $service = app(ActivityAssessmentWorkspace::class);

        return [$match[1], ($match[1] === 'form' ? $service->forms($activity) : $service->recaps($activity))->findOrFail((int) $match[2])];
    }

    public function applyPublication(string $reference, ?bool $publish = null): void
    {
        $activity = $this->activity('publish');
        [$kind, $item] = $this->publicationItem($activity, $reference);
        $current = match ($kind) {
            'form' => $item->results_published_at,
            'awards' => $item->awards_published_at,
            default => $item->published_at,
        };
        $service = app(PublicAssessmentService::class);
        $settings = $publish === false ? null : ($this->publicationSettings[$reference] ?? PublicAssessmentService::DEFAULT_VISIBILITY);
        $publish ??= $current !== null && $current->lte(now());
        if ($kind === 'form') {
            if ($publish && (! $activity->is_public || $activity->approval_status !== 'approved'
                || ! in_array($activity->status, ['published', 'ongoing', 'completed'], true))) {
                throw ValidationException::withMessages(['publication' => 'Jadikan kegiatan tersedia untuk publik sebelum menerbitkan hasil.']);
            }
            $service->setPublished($item, $publish, $settings);
        } else {
            $service->setRecapPublished($activity, $item, $kind, $publish, $settings);
        }
        $this->reset('publicationPreview');
    }

    public function bulkPublication(bool $publish): void
    {
        $this->activity('publish');
        $this->validate(['selectedPublications' => ['required', 'array', 'min:1'], 'selectedPublications.*' => ['string', 'distinct']]);
        $references = $this->selectedPublications;
        sort($references);
        DB::transaction(function () use ($references, $publish): void {
            foreach ($references as $reference) {
                $this->applyPublication($reference, $publish);
            }
        }, 3);
        $this->reset('selectedPublications');
    }

    public function previewPublication(string $reference): void
    {
        $activity = $this->activity('publish');
        [$kind, $item] = $this->publicationItem($activity, $reference);
        if ($kind !== 'form') {
            app(ActivityAssessmentWorkspace::class)->checkRecapSources($activity, $item);
        }
        $service = app(PublicAssessmentService::class);
        $settings = $service->validateVisibility($this->publicationSettings[$reference] ?? PublicAssessmentService::DEFAULT_VISIBILITY, $kind);
        $this->publicationPreview = $kind === 'form' ? $service->formPresentation($item, $settings) : $service->recapPresentation($item, $kind, $settings);
    }

    public function export(ActivityAssessmentWorkspace $service, BulkDocumentRegistry $exports): StreamedResponse
    {
        abort_unless(auth()->user()->can('reports.export') || $this->global, 403);
        $activity = $this->activity();
        $recap = $service->recaps($activity)->findOrFail($this->recapId);
        $service->checkRecapSources($activity, $recap);
        $data = $recap->snapshot ?? $service->calculate($activity, $recap->configuration);
        $rows = [['Peringkat', 'Peserta', ...array_column($data['forms'], 'title'), 'Kelengkapan', 'Nilai akhir', 'Status']];
        foreach ($data['rows'] as $row) {
            $rows[] = [$row['rank'], $row['name'], ...array_map(fn ($id) => isset($row['scores'][$id]) ? (string) $row['scores'][$id] : null, array_keys($data['forms'])),
                $row['complete'].'/'.count($data['forms']), $row['score'] === null ? null : (string) $row['score'], $recap->snapshot ? 'Final' : 'Draft'];
        }
        $service->audit($recap, 'recap_exported');

        return response()->streamDownload(fn () => print $exports->csv($rows), 'rekap-penilaian-'.$recap->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function render(): View
    {
        $service = app(ActivityAssessmentWorkspace::class);
        $activity = $this->activity();
        $forms = $service->sourceForms($activity)->with(['activity', 'criteria', 'targets.student', 'targets.scoutUnit', 'targets.members.student', 'targets.activityEntry.members', 'targets.scores', 'judges'])->orderBy('id')->get();
        $ownForms = $forms->where('activity_id', $activity->id);
        $sourceActivities = $forms->where('activity_id', '!=', $activity->id)->map->activity->filter()->unique('id');
        $visibleForms = $this->formScope === 'all' ? $forms : $forms->where('activity_id', $this->formScope === 'self' ? $activity->id : (int) $this->formScope);
        $formRows = $forms->mapWithKeys(fn ($form): array => [$form->id => $service->formRows($form)]);
        $recaps = $service->recaps($activity)->latest('id')->get();
        $publicationItems = [];
        if ($this->tab === 'publication') {
            foreach ($ownForms as $form) {
                $publicationItems['form:'.$form->id] = ['item' => $form, 'kind' => 'form', 'title' => $form->title, 'date' => $form->results_published_at,
                    'actor' => $form->results_published_by, 'ready' => $form->isPublished() && collect($formRows[$form->id])->whereNotNull('score')->isNotEmpty(), 'stored' => $form->public_visibility];
            }
            foreach ($recaps as $record) {
                $publicationItems['recap:'.$record->id] = ['item' => $record, 'kind' => 'recap', 'title' => $record->name, 'date' => $record->published_at,
                    'actor' => $record->results_published_by, 'ready' => $record->snapshot !== null, 'stored' => $record->public_visibility];
                $publicationItems['awards:'.$record->id] = ['item' => $record, 'kind' => 'awards', 'title' => $record->name, 'date' => $record->awards_published_at,
                    'actor' => $record->awards_published_by, 'ready' => ! empty($record->snapshot['awards']), 'stored' => $record->awards_visibility];
            }
            foreach ($publicationItems as $key => $entry) {
                $this->publicationSettings[$key] ??= $entry['stored'] ?? PublicAssessmentService::DEFAULT_VISIBILITY;
            }
        }
        $publishers = User::query()->whereKey(array_values(array_filter(array_column($publicationItems, 'actor'))))->pluck('name', 'id');
        $importForm = $ownForms->firstWhere('id', $this->importFormId);
        $entries = $importForm ? $service->registeredEntries($activity, $importForm)->orderBy('name')->get(['id', 'name']) : collect();
        $recap = $recaps->firstWhere('id', $this->recapId);
        $preview = null;
        $previewError = null;
        try {
            if ($recap) {
                $service->checkRecapSources($activity, $recap);
            }
            $preview = $this->editing && $this->selectedForms !== [] ? $service->calculate($activity, $this->configuration())
                : ($recap?->snapshot ?? ($recap ? $service->calculate($activity, $recap->configuration) : null));
        } catch (ValidationException $exception) {
            $previewError = $exception->getMessage();
        } catch (HttpException $exception) {
            throw_unless($exception->getStatusCode() === 403, $exception);
            $previewError = 'Akses terhadap salah satu sumber rekap sudah berubah.';
            $recap = null;
        }
        $rows = collect($preview['rows'] ?? [])->filter(fn ($row): bool => str_contains(mb_strtolower($row['name']), mb_strtolower(trim($this->search)))
            && ($this->resultFilter === '' || ($this->resultFilter === 'ranked') === ($row['rank'] !== null)));
        if ($this->sort === 'name') {
            $rows = $rows->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
        }
        $page = $this->getPage('recapPage');
        $rows = new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page, ['pageName' => 'recapPage']);
        $issuerSchoolId = $activity->school_id ?? $activity->organizer_school_id;
        $affected = $recap && $recap->history && $issuerSchoolId !== null && (! $this->global || auth()->user()->isSuperAdmin())
            ? ReportVerification::query()->where('school_id', $issuerSchoolId)
                ->where('metadata->assessment_recap->id', $recap->id)->where('registry_status', 'issued')->whereNull('revision_root_id')->get(['code', 'title'])
            : collect();

        $awardIssuanceLimit = $this->tab === 'recaps' && ! empty($preview['awards'])
            ? app(DocumentIssuanceLimits::class)->limit('individual')
            : 0;

        return view('livewire.assessments.activities.workspace', compact('activity', 'forms', 'ownForms', 'visibleForms', 'sourceActivities', 'formRows', 'recaps', 'recap', 'preview', 'previewError', 'rows', 'affected', 'entries', 'importForm', 'publicationItems', 'publishers', 'awardIssuanceLimit'));
    }
}
