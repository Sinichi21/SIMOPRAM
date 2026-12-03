<?php

namespace App\Livewire\Reports\PublishedDocuments;

use App\Enums\ScoutAdministrationType;
use App\Models\Activity;
use App\Models\Classroom;
use App\Models\DocumentBatch;
use App\Models\LetterField;
use App\Models\LetterType;
use App\Models\ReportVerification;
use App\Models\ScoutGroup;
use App\Models\ScoutLevel;
use App\Models\ScoutUnit;
use App\Models\Semester;
use App\Services\ActivityAssessmentWorkspace;
use App\Services\BulkDocumentRegistry;
use App\Services\DocumentApprovalService;
use App\Services\DocumentIssuanceLimits;
use App\Services\DocumentSignatoryService;
use App\Services\ExternalDocumentRegistry;
use App\Services\LetterAdministrationBootstrapService;
use App\Services\LetterTypeCatalog;
use App\Services\ReportVerificationService;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public bool $showRegistryForm = false;

    public array $registry = [];

    #[Locked]
    public array $assessmentSource = [];

    public string $registrySemester = 'active';

    #[Locked]
    public ?string $registryToken = null;

    public string $registryCancellationReason = '';

    #[Locked]
    public int $bulkStep = 0;

    public string $bulkMode = 'individual';

    public string $bulkGroupName = '';

    public string $bulkExternalNames = '';

    public string $bulkSearch = '';

    public ?int $bulkClassroom = null;

    public ?int $bulkLevel = null;

    public ?int $bulkUnit = null;

    public ?int $bulkGroup = null;

    public ?int $bulkActivity = null;

    public string $bulkMembership = '';

    public string $bulkMembershipStatus = 'active';

    public string $recipientTab = 'registered';

    public string $externalInput = '';

    public array $signatories = [['source' => 'manual']];

    public string $signatorySearch = '';

    #[Locked]
    public array $signatoryPreview = [];

    #[Locked]
    public array $bulkPersonIds = [];

    #[Locked]
    public array $bulkPreview = [];

    #[Locked]
    public int $bulkPreviewCount = 0;

    public bool $showBatches = false;

    public ?int $batchFilter = null;

    public string $bulkCancellationReason = '';

    public function mount(LetterAdministrationBootstrapService $bootstrap, BulkDocumentRegistry $bulk): void
    {
        $id = request()->integer('assessmentRecap');
        if ($id <= 0) {
            return;
        }
        $this->openBulkRegistry($bootstrap);
        $schoolId = app(SchoolContext::class)->id();
        $recap = app(ActivityAssessmentWorkspace::class)->issuanceRecap($id, $schoolId);
        $activity = Activity::withoutGlobalScope('school')->findOrFail($recap->activity_id);
        $award = $recap->snapshot['awards'][request()->integer('award', -1)] ?? null;
        $requestedWinner = request()->string('winner')->toString();
        $collective = ($recap->snapshot['mode'] ?? null) === 'team';
        $all = $requestedWinner === 'all' && ! $collective;
        $winners = collect($award['winners'] ?? [])->when(! $all, fn ($rows) => $rows->where('key', $requestedWinner))->values();
        abort_unless($award && $winners->isNotEmpty() && ! $award['conflict'], 404);
        $mode = $collective ? 'collective' : 'individual';
        $limit = app(DocumentIssuanceLimits::class)->limit($mode);
        abort_if($winners->count() > $limit, 422, 'Jumlah penerima penghargaan melebihi batas '.$limit.' orang.');
        $winner = $winners->first();
        $people = $collective ? $winner['members'] : $winners->all();
        abort_if(count($people) > $limit, 422, 'Jumlah penerima penghargaan melebihi batas '.$limit.' orang.');

        $this->assessmentSource = [
            'id' => $recap->id, 'version' => $recap->snapshot['version'], 'award' => $award['name'],
            'source_form' => ($award['form'] ?? null) ?: null, 'source_criterion' => ($award['criterion'] ?? null) ?: null,
            'source_activity_id' => $award['source_activity_id'] ?? $recap->activity_id,
            'winner' => $all ? $winners->count().' penerima' : $winner['name'], 'rank' => $all ? null : $winner['rank'],
            'activity' => $recap->snapshot['activity'], 'members' => $collective ? $winner['members'] : [],
            'positions' => $winners->map(fn (array $row): array => ['key' => $row['key'], 'name' => $row['name'], 'rank' => $row['rank']])->all(),
        ];
        $this->registry['title'] = $award['name'];
        if ($activity->school_id === $schoolId && $activity->semester_id) {
            $this->registrySemester = (string) $activity->semester_id;
            $this->registry['activity_id'] = $activity->id;
        }
        $this->bulkMode = $mode;
        $this->bulkGroupName = $collective ? $winner['name'] : '';
        $keys = collect($people)->filter(fn (array $person): bool => filled($person['student_id'] ?? null))
            ->map(fn (array $person): string => $person['person_id'] ? 'person:'.$person['person_id'] : 'student:'.$person['student_id']);
        $this->bulkPersonIds = $bulk->whereRecipientKeys($bulk->recipientCandidates(status: ''), $keys->all())->get()
            ->map(fn ($person): string => $person->identity_type.':'.$person->identity_id)->values()->all();
        $external = collect($people)->reject(fn (array $person): bool => $person['student_id'] &&
            in_array($person['person_id'] ? 'person:'.$person['person_id'] : 'student:'.$person['student_id'], $this->bulkPersonIds, true));
        abort_if($external->pluck('name')->map(fn (string $name): string => mb_strtolower(trim($name)))->duplicates()->isNotEmpty(), 422,
            'Ada penerima eksternal dengan nama sama. Buka wizard per penerima agar identitas tidak tergabung.');
        $this->bulkExternalNames = $people === [] ? $winner['name'] : $external->pluck('name')->implode("\n");
    }

    public function openRegistry(LetterAdministrationBootstrapService $bootstrap): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        $this->baseQuery();
        $this->reset(['assessmentSource', 'registrySemester', 'bulkStep', 'bulkMode', 'bulkGroupName', 'bulkExternalNames', 'bulkSearch',
            'bulkClassroom', 'bulkLevel', 'bulkUnit', 'bulkGroup', 'bulkActivity', 'bulkMembership', 'bulkMembershipStatus', 'bulkPersonIds', 'bulkPreview', 'bulkPreviewCount',
            'recipientTab', 'externalInput', 'signatories', 'signatorySearch', 'signatoryPreview']);
        $this->resetPage('recipientsPage');
        $this->resetPage('selectedRecipientsPage');
        $bootstrap->ensureForSchool(app(SchoolContext::class)->id());
        $this->registry = [
            'document_date' => now()->toDateString(),
            'administration_type' => ScoutAdministrationType::Mabigus->value,
            'security_classification' => 'Biasa',
        ];
        $this->registryToken = bin2hex(random_bytes(24));
        $this->resetValidation();
        $this->showRegistryForm = true;
    }

    public function openBulkRegistry(LetterAdministrationBootstrapService $bootstrap): void
    {
        $this->openRegistry($bootstrap);
        $this->bulkStep = 1;
    }

    public function addDocumentType(string $name, LetterTypeCatalog $catalog): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        $this->baseQuery();
        abort_unless($this->showRegistryForm && $this->registryToken !== null && $this->bulkStep <= 1, 409);

        $type = $catalog->add($name);
        $this->registry['type_id'] = $type->id;
        $this->resetErrorBag(['newDocumentType', 'registry.type_id']);
    }

    public function updatedRegistrySemester(): void
    {
        $this->registry['activity_id'] = null;
        $this->resetErrorBag('registry.activity_id');
    }

    public function editSignatory(string $action, int $index = 0): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        abort_unless($this->showRegistryForm && in_array($this->bulkStep, [0, 1], true), 409);
        if ($action === 'add' && count($this->signatories) < 10) {
            $this->signatories[] = ['source' => 'manual'];
        } elseif ($action === 'remove' && isset($this->signatories[$index])) {
            unset($this->signatories[$index]);
            $this->signatories = array_values($this->signatories) ?: [['source' => 'manual']];
        } elseif (in_array($action, ['up', 'down'], true)) {
            $other = $index + ($action === 'up' ? -1 : 1);
            if (isset($this->signatories[$index], $this->signatories[$other])) {
                [$this->signatories[$index], $this->signatories[$other]] = [$this->signatories[$other], $this->signatories[$index]];
            }
        }
        $this->resetErrorBag('signatories');
    }

    public function toggleRecipient(string $key, BulkDocumentRegistry $service): void
    {
        $this->authorizeRecipients();
        if (in_array($key, $this->bulkPersonIds, true)) {
            $this->removeBulkRecipient($key);

            return;
        }

        if (! $service->whereRecipientKeys($this->bulkCandidatesQuery($service), [$key])->exists()) {
            $this->addError('bulkPersonIds', 'Penerima tidak ditemukan atau tidak dapat diakses.');

            return;
        }
        $this->addBulkPeople([$key]);
    }

    public function addFilteredBulkRecipients(BulkDocumentRegistry $service): void
    {
        $this->authorizeRecipients();
        $query = $this->bulkCandidatesQuery($service);
        $limit = $this->recipientLimit();
        if ($query->count() > $limit) {
            $this->addError('bulkPersonIds', 'Hasil filter melebihi batas '.$limit.' orang. Persempit filter penerima.');

            return;
        }

        $keys = $query->limit($limit + 1)->get(['identity_type', 'identity_id'])
            ->map(fn (object $row): string => $row->identity_type.':'.$row->identity_id)->all();
        if ($keys === []) {
            $this->addError('bulkPersonIds', 'Tidak ada anggota yang sesuai dengan filter.');

            return;
        }
        $this->addBulkPeople($keys);
    }

    public function addVisibleRecipients(BulkDocumentRegistry $service): void
    {
        $this->authorizeRecipients();
        $keys = $this->bulkCandidatesQuery($service)->forPage($this->getPage('recipientsPage'), 10)->get()
            ->map(fn (object $row): string => $row->identity_type.':'.$row->identity_id)->all();
        $this->addBulkPeople($keys);
    }

    private function addBulkPeople(array $personIds): void
    {
        $ids = array_unique([...$this->bulkPersonIds, ...$personIds]);
        $limit = $this->recipientLimit();
        if (count($ids) + count($this->externalRecipientNames()) + $this->organizationCount() > $limit) {
            $this->addError('bulkPersonIds', 'Daftar penerima melebihi batas '.$limit.' orang. Persempit filter atau hapus beberapa pilihan.');

            return;
        }

        $this->bulkPersonIds = array_values($ids);
        $this->resetErrorBag(['bulkPersonIds', 'bulkExternalNames']);
    }

    private function bulkCandidatesQuery(BulkDocumentRegistry $service): QueryBuilder
    {
        return $service->recipientCandidates($this->bulkSearch, $this->bulkClassroom, $this->bulkLevel, $this->bulkUnit, $this->bulkGroup, $this->bulkMembership, $this->bulkMembershipStatus, $this->bulkActivity);
    }

    public function removeBulkRecipient(string $key): void
    {
        $this->authorizeRecipients();
        $this->bulkPersonIds = array_values(array_diff($this->bulkPersonIds, [$key]));
        $this->resetErrorBag(['bulkPersonIds', 'bulkExternalNames']);
    }

    public function addExternalRecipients(BulkDocumentRegistry $service): void
    {
        $this->authorizeRecipients();
        $this->validate(['externalInput' => ['required', 'string', 'max:'.DocumentIssuanceLimits::MAX_EXTERNAL_INPUT]], ['externalInput.required' => 'Silakan masukkan nama penerima eksternal.']);
        $names = $service->externalNames($this->bulkExternalNames."\n".$this->externalInput);
        $limit = $this->recipientLimit();
        if (count($names) + count($this->bulkPersonIds) + $this->organizationCount() > $limit) {
            $this->addError('externalInput', 'Daftar penerima melebihi batas '.$limit.' orang.');

            return;
        }
        foreach ($names as $name) {
            if (mb_strlen($name) > DocumentIssuanceLimits::MAX_NAME_LENGTH) {
                $this->addError('externalInput', 'Setiap nama penerima maksimal 255 karakter.');

                return;
            }
        }

        $this->bulkExternalNames = implode("\n", $names);
        $this->reset('externalInput');
        $this->resetErrorBag(['externalInput', 'bulkExternalNames']);
    }

    public function removeExternalRecipient(int $index): void
    {
        $this->authorizeRecipients();
        $names = $this->externalRecipientNames();
        unset($names[$index]);
        $this->bulkExternalNames = implode("\n", $names);
    }

    public function clearRecipients(): void
    {
        $this->authorizeRecipients();
        $this->reset(['bulkPersonIds', 'bulkExternalNames']);
        unset($this->registry['organization'], $this->registry['organization_contact'], $this->registry['organization_position'], $this->registry['organization_address']);
        $this->resetErrorBag(['bulkPersonIds', 'bulkExternalNames']);
    }

    public function resetRecipientFilters(): void
    {
        $this->authorizeRecipients();
        $this->reset(['bulkSearch', 'bulkClassroom', 'bulkLevel', 'bulkUnit', 'bulkGroup', 'bulkActivity', 'bulkMembership', 'bulkMembershipStatus']);
        $this->resetPage('recipientsPage');
        $this->resetErrorBag('bulkPersonIds');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['bulkSearch', 'bulkClassroom', 'bulkLevel', 'bulkUnit', 'bulkGroup', 'bulkActivity', 'bulkMembership', 'bulkMembershipStatus'], true)) {
            $this->resetPage('recipientsPage');
            $this->resetErrorBag('bulkPersonIds');
        }
    }

    private function authorizeRecipients(): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        abort_unless($this->showRegistryForm && in_array($this->bulkStep, [0, 2], true) && $this->registryToken !== null, 409);
        $this->baseQuery();
    }

    private function externalRecipientNames(): array
    {
        return app(BulkDocumentRegistry::class)->externalNames($this->bulkExternalNames);
    }

    private function recipientLimit(): int
    {
        return app(DocumentIssuanceLimits::class)->limit($this->bulkStep === 0 ? 'collective' : $this->bulkMode);
    }

    private function organizationCount(): int
    {
        return (int) ($this->bulkStep === 0 && filled($this->registry['organization'] ?? null));
    }

    public function nextBulkStep(BulkDocumentRegistry $service): void
    {
        $this->authorizeBulkStep($this->bulkStep);
        if ($this->bulkStep === 1) {
            $data = $this->validateRegistry(true);
            $this->signatoryPreview = $this->registrySignatories($data['administration_type']);
            $this->validate([
                'bulkMode' => ['required', Rule::in(['individual', 'collective'])],
                'bulkGroupName' => ['required_if:bulkMode,collective', 'nullable', 'string', 'max:255'],
            ]);
            $this->bulkStep = 2;
        } elseif ($this->bulkStep === 2) {
            $recipients = $service->recipients($this->bulkPersonIds, $this->bulkExternalNames, $this->bulkMode);
            $this->bulkPreviewCount = count($recipients);
            $this->bulkPreview = array_slice($recipients, 0, 20);
            $this->bulkStep = 3;
        }
    }

    public function previousBulkStep(): void
    {
        $this->authorizeBulkStep($this->bulkStep);
        $this->bulkStep = max(1, $this->bulkStep - 1);
    }

    public function saveBulk(string $status, BulkDocumentRegistry $service): void
    {
        $this->authorizeBulkStep(3);
        $data = $this->validateRegistry(true);
        if ($this->assessmentSource !== []) {
            $recap = app(ActivityAssessmentWorkspace::class)->issuanceRecap($this->assessmentSource['id'], app(SchoolContext::class)->id());
            if (($recap->snapshot['version'] ?? null) !== $this->assessmentSource['version']) {
                throw ValidationException::withMessages(['registry' => 'Rekap telah berubah. Buka kembali wizard dari hasil final terbaru.']);
            }
            $data['assessment_recap'] = $this->assessmentSource;
            $data['activity_id'] = $recap->activity_id;
            $data['event_name'] = $this->assessmentSource['activity']['name'];
        }
        $data['signatories'] = $this->registrySignatories($data['administration_type']);
        $validated = $this->validate([
            'bulkMode' => ['required', Rule::in(['individual', 'collective'])],
            'bulkGroupName' => ['required_if:bulkMode,collective', 'nullable', 'string', 'max:255'],
            'bulkExternalNames' => ['nullable', 'string', 'max:'.DocumentIssuanceLimits::MAX_EXTERNAL_INPUT],
        ]);
        try {
            $batch = $service->create(
                $data,
                $validated['bulkMode'], $validated['bulkGroupName'], $this->bulkPersonIds,
                $validated['bulkExternalNames'] ?? '', $this->registryToken, $status,
            );
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('registry', 'Status batch belum dapat dikonfirmasi. Coba lagi dari formulir ini.');

            return;
        }
        $this->showRegistryForm = false;
        $this->showBatches = true;
        $this->batchFilter = $batch->id;
        $this->resetFilters(false);
        session()->flash('status', 'Batch berhasil disimpan.');
    }

    public function processBatch(int $batchId, string $status, BulkDocumentRegistry $service): void
    {
        try {
            $service->transition($batchId, $status, $this->bulkCancellationReason);
        } catch (ValidationException $exception) {
            $this->addError('bulkBatch', collect($exception->errors())->flatten()->first());

            return;
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('bulkBatch', 'Status batch belum dapat dikonfirmasi. Coba ulangi tindakan ini.');

            return;
        }

        $this->reset('bulkCancellationReason');
        $this->resetErrorBag('bulkBatch');
        $this->batchFilter = $batchId;
        $this->resetFilters(false);
        session()->flash('status', 'Status batch berhasil diperbarui.');
    }

    public function filterBatch(int $batchId): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        $batch = DocumentBatch::query()->where('school_id', app(SchoolContext::class)->id())->findOrFail($batchId);
        $this->batchFilter = $batch->id;
        $this->resetFilters(false);
    }

    public function exportBatch(int $batchId, string $format, BulkDocumentRegistry $service): StreamedResponse
    {
        return $service->export($batchId, $format);
    }

    private function authorizeBulkStep(int $step): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        abort_unless($step > 0 && $this->bulkStep === $step && $this->registryToken !== null, 409);
        $this->baseQuery();
    }

    public function registerExternal(string $status, ExternalDocumentRegistry $service, BulkDocumentRegistry $recipients): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        abort_unless($this->registryToken !== null, 409, 'Buka formulir registrasi terlebih dahulu.');
        $this->baseQuery();
        abort_unless($this->bulkStep === 0, 409);
        $data = $this->validateRegistry(false);
        $data['signatories'] = $this->registrySignatories($data['administration_type']);
        if ($this->bulkPersonIds !== [] || trim($this->bulkExternalNames) !== '') {
            $data['recipients'] = $recipients->recipients($this->bulkPersonIds, $this->bulkExternalNames, 'collective', $this->organizationCount());
        }
        $organization = trim((string) ($data['organization'] ?? ''));
        if ($organization !== '') {
            $data['recipients'][] = [
                'type' => 'organization',
                'name' => $organization,
                'person_id' => null,
                'contact' => $data['organization_contact'] ?? null,
                'position' => $data['organization_position'] ?? null,
                'address' => $data['organization_address'] ?? null,
            ];
        }
        unset($data['organization'], $data['organization_contact'], $data['organization_position'], $data['organization_address']);
        if (blank($data['recipient'] ?? null)) {
            $names = array_column($data['recipients'] ?? [], 'name');
            if ($names === []) {
                throw ValidationException::withMessages(['registry.recipient' => 'Silakan pilih minimal satu penerima atau isi ringkasan tujuan.']);
            }
            $data['recipient'] = count($names) === 1 ? $names[0] : count($names).' penerima · '.$names[0];
            $data['recipient'] = mb_substr($data['recipient'], 0, 255);
        }
        $document = $service->register($data, $status, $this->registryToken);
        $this->redirectRoute('reports.published-documents.show', ['code' => $document->code]);
    }

    private function validateRegistry(bool $bulk): array
    {
        $schoolId = app(SchoolContext::class)->id();
        $rules = [
            'registry.title' => ['required', 'string', 'max:255'],
            'registry.type_id' => ['required', 'integer', Rule::exists(LetterType::class, 'id')->where('is_active', true)
                ->where(fn (QueryBuilder $query): QueryBuilder => $query->where(fn (QueryBuilder $scope): QueryBuilder => $scope->where('school_id', $schoolId)->orWhereNull('school_id')))],
            'registry.activity_id' => ['nullable', 'integer'],
            'registry.field_id' => ['required', 'integer'],
            'registry.administration_type' => ['required', Rule::enum(ScoutAdministrationType::class)],
            'registry.security_classification' => ['required', Rule::in(['Biasa', 'Terbatas', 'Rahasia'])],
            'registry.document_date' => ['required', 'date_format:Y-m-d'],
            'registry.signatory' => ['nullable', 'string', 'max:255'],
            'registry.signatory_position' => ['nullable', 'string', 'max:255'],
            'registry.notes' => ['nullable', 'string', 'max:2000'],
        ];
        if (! $bulk) {
            $rules['registry.recipient'] = ['nullable', 'string', 'max:255'];
            $rules['registry.organization'] = ['nullable', 'string', 'max:255'];
            $rules['registry.organization_contact'] = ['nullable', 'string', 'max:255'];
            $rules['registry.organization_position'] = ['nullable', 'string', 'max:255'];
            $rules['registry.organization_address'] = ['nullable', 'string', 'max:500'];
            $rules['bulkExternalNames'] = ['nullable', 'string', 'max:'.DocumentIssuanceLimits::MAX_EXTERNAL_INPUT];
        }

        $data = $this->validate($rules, [], ['registry.type_id' => 'jenis dokumen', 'registry.activity_id' => 'kegiatan'])['registry'];
        if (filled($data['activity_id'] ?? null)) {
            $activity = $this->registryActivityQuery($schoolId)->find($data['activity_id']);
            if ($activity === null) {
                throw ValidationException::withMessages(['registry.activity_id' => 'Pilih kegiatan dari semester sekolah aktif.']);
            }

            $data['activity_id'] = $activity->id;
            $data['event_name'] = $activity->title;
        }

        return $data;
    }

    private function registryActivityQuery(int $schoolId): Builder
    {
        return Activity::query()->where('school_id', $schoolId)
            ->whereHas('semester', fn (Builder $semester): Builder => $semester->where('school_id', $schoolId));
    }

    private function registrySignatories(string $issuer): array
    {
        $data = $this->validate([
            'signatories' => ['array', 'max:10'],
            'signatories.*.source' => ['required', Rule::in(['configured', 'member', 'manual'])],
            'signatories.*.reference' => ['nullable', 'string', 'max:100'],
            'signatories.*.name' => ['nullable', 'string', 'max:255'],
            'signatories.*.position' => ['nullable', 'string', 'max:255'],
            'signatories.*.institution' => ['nullable', 'string', 'max:255'],
        ]);

        return app(DocumentSignatoryService::class)->registrySnapshots($data['signatories'], app(SchoolContext::class)->id(), $issuer);
    }

    public function transitionExternal(int $documentId, string $status, ExternalDocumentRegistry $service): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        $this->baseQuery()->findOrFail($documentId);
        $document = $service->transition($documentId, $status, $this->registryCancellationReason);
        $this->reset('registryCancellationReason');
        $this->redirectRoute('reports.published-documents.show', ['code' => $document->code]);
    }

    public function approve(int $documentId, DocumentApprovalService $service): void
    {
        $service->approve($documentId);
        session()->flash('status', 'Persetujuan dokumen berhasil dicatat.');
    }

    public string $status = '';

    public string $documentType = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public ?int $revokeId = null;

    public string $revocationReason = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedDocumentType(): void
    {
        $this->resetPage();
    }

    public function updatedDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatedDateTo(): void
    {
        $this->resetPage();
    }

    public function resetFilters(bool $resetBatch = true): void
    {
        $this->reset(['search', 'status', 'documentType', 'dateFrom', 'dateTo']);
        if ($resetBatch) {
            $this->reset('batchFilter');
        }
        $this->resetPage();
    }

    public function startRevoke(int $verificationId): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);
        $verification = $this->baseQuery()->findOrFail($verificationId);
        abort_if($verification->isRevoked() || in_array($verification->registry_status, ['draft', 'reserved', 'cancelled'], true), 409);
        $this->revokeId = $verification->id;
        $this->revocationReason = '';
        $this->resetValidation();
    }

    public function cancelRevoke(): void
    {
        $this->revokeId = null;
        $this->revocationReason = '';
        $this->resetValidation();
    }

    public function revoke(ReportVerificationService $service): void
    {
        abort_unless(auth()->user()?->can('report_verifications.manage'), 403);

        $this->validate([
            'revocationReason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        abort_unless($this->revokeId, 422, 'Dokumen yang akan dicabut belum dipilih.');

        $verification = $this->baseQuery()->findOrFail($this->revokeId);
        abort_if(in_array($verification->registry_status, ['draft', 'reserved', 'cancelled'], true), 409);
        $service->revoke($verification, $this->revocationReason, auth()->id());
        $this->cancelRevoke();

        session()->flash(
            'status',
            'Dokumen berhasil dicabut. QR lama tetap dapat dipindai dan akan menampilkan status Dicabut.'
        );
    }

    protected function baseQuery(): Builder
    {
        abort_unless(auth()->user()?->can('report_verifications.view'), 403);
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 409, 'Pilih sekolah aktif terlebih dahulu.');

        return ReportVerification::query()->where('school_id', $schoolId)->whereNull('revision_root_id')
            ->when(auth()->user()->system_role === 'principal', fn (Builder $query): Builder => $query->whereJsonContains('required_signatory_ids', auth()->id()));
    }

    protected function applyStatusFilter(Builder $query): void
    {
        if (in_array($this->status, ['draft', 'reserved', 'cancelled'], true)) {
            $query->where('registry_status', $this->status);

            return;
        }

        if ($this->status === 'pending') {
            $query->whereNull('revoked_at')->whereNull('superseded_by_id')->whereNull('approval_completed_at')
                ->whereJsonLength('required_signatories', '>', 0)
                ->whereDoesntHave('closure', fn ($closure) => $closure->where('status', 'reopened'));

            return;
        }

        if ($this->status === 'revoked') {
            $query->whereNotNull('revoked_at');

            return;
        }

        if ($this->status === 'superseded') {
            $this->onlySuperseded($query);

            return;
        }

        if ($this->status === 'valid') {
            $this->withoutPendingApprovals($query);
            $query->whereNull('revoked_at')->whereNull('superseded_by_id')->where(function ($q): void {
                $q->whereNull('semester_closure_id')
                    ->orWhereHas('closure', fn ($closure) => $closure->where('status', 'locked'));
            });
        }
    }

    protected function statistics(): array
    {
        $base = $this->baseQuery();
        $valid = clone $base;
        $this->withoutPendingApprovals($valid);

        return [
            'total' => (clone $base)->count(),
            'valid' => $valid
                ->whereNull('revoked_at')
                ->whereNull('superseded_by_id')
                ->where(function ($q): void {
                    $q->whereNull('semester_closure_id')
                        ->orWhereHas('closure', fn ($closure) => $closure->where('status', 'locked'));
                })
                ->count(),
            'superseded' => $this->onlySuperseded(clone $base)->count(),
            'reserved' => (clone $base)->where('registry_status', 'reserved')->count(),
            'revoked' => (clone $base)->whereNotNull('revoked_at')->count(),
            'verification_count' => (int) (clone $base)->sum('verification_count'),
        ];
    }

    protected function onlySuperseded(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where(function (Builder $query): void {
            $query->whereNotNull('superseded_by_id')
                ->orWhereHas('closure', fn (Builder $closure) => $closure->where('status', 'reopened'));
        });
    }

    protected function withoutPendingApprovals(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('registry_status')->orWhere('registry_status', 'issued'))
            ->where(fn ($query) => $query->whereNull('required_signatories')
                ->orWhereJsonLength('required_signatories', 0)
                ->orWhereNotNull('approval_completed_at'));
    }

    public function render(BulkDocumentRegistry $bulkRegistry, DocumentSignatoryService $signatoryService): View
    {
        $query = $this->baseQuery()->with([
            'closure.academicYear',
            'closure.semester',
            'issuer',
            'revoker',
            'source',
        ]);

        if (trim($this->search) !== '') {
            $term = '%'.trim($this->search).'%';
            $query->where(function ($q) use ($term): void {
                $q->where('code', 'like', $term)
                    ->orWhere('snapshot_checksum', 'like', $term)
                    ->orWhere('document_number', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhereDocumentMetadataMatches($term)
                    ->orWhereHas('issuer', fn ($issuer) => $issuer->where('name', 'like', $term));
            });
        }

        if ($this->documentType !== '') {
            $query->ofListedType($this->documentType);
        }

        if ($this->batchFilter !== null) {
            $query->where('document_batch_id', $this->batchFilter);
        }

        if ($this->dateFrom !== '') {
            $query->whereDate('issued_at', '>=', $this->dateFrom);
        }

        if ($this->dateTo !== '') {
            $query->whereDate('issued_at', '<=', $this->dateTo);
        }

        $this->applyStatusFilter($query);

        $documents = $query->orderByRaw('COALESCE(issued_at, created_at) DESC')->orderByDesc('id')->paginate(20);
        $documentTypes = ReportVerification::listedTypeOptions($this->baseQuery());
        $showOptions = $this->showRegistryForm && auth()->user()->can('report_verifications.manage');
        $schoolId = app(SchoolContext::class)->id();
        $showRecipients = $showOptions && in_array($this->bulkStep, [0, 2], true);
        $showSignatories = $showOptions && $this->bulkStep <= 1;
        $sources = array_column($this->signatories, 'source');
        $memberReferences = array_column($this->signatories, 'reference');
        $signatorySearch = mb_strtolower(mb_substr(trim($this->signatorySearch), 0, 100));
        $selectedPeople = $showRecipients && $this->bulkPersonIds !== []
            ? $bulkRegistry->whereRecipientKeys($bulkRegistry->recipientCandidates(status: ''), $this->bulkPersonIds)->get()
            : collect();
        $selectedExternal = $showRecipients ? $this->externalRecipientNames() : [];
        $selectedCount = $selectedPeople->count() + count($selectedExternal);
        $pageSize = 20;
        $selectedLastPage = max(1, (int) ceil($selectedCount / $pageSize));
        $selectedPage = min($selectedLastPage, max(1, $this->getPage('selectedRecipientsPage')));
        $offset = ($selectedPage - 1) * $pageSize;
        $visiblePeople = $selectedPeople->slice($offset, $pageSize);

        return view('livewire.reports.published-documents.index', [
            'documents' => $documents,
            'statistics' => $this->statistics(),
            'documentTypes' => $documentTypes,
            'letterTypes' => $showOptions ? LetterType::query()->visibleTo($schoolId)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get() : collect(),
            'registrySemesters' => $showOptions && $this->bulkStep <= 1
                ? Semester::query()->where('school_id', $schoolId)->with('academicYear')->latest('start_date')->get() : collect(),
            'registryActivities' => $showOptions ? $this->registryActivityQuery($schoolId)
                ->when($this->registrySemester === 'active',
                    fn (Builder $query): Builder => $query->whereHas('semester', fn (Builder $semester): Builder => $semester->where('is_active', true)),
                    fn (Builder $query): Builder => $query->where('semester_id', (int) $this->registrySemester))
                ->latest('start_at')->pluck('title', 'id') : collect(),
            'letterFields' => $showOptions ? LetterField::query()->where('school_id', $schoolId)->where('is_active', true)->orderBy('sort_order')->get() : collect(),
            'bulkCandidates' => $showRecipients && $this->recipientTab === 'registered' ? $this->bulkCandidatesQuery($bulkRegistry)->paginate(10, pageName: 'recipientsPage') : null,
            'bulkSelected' => $visiblePeople,
            'externalSelected' => array_slice($selectedExternal, max(0, $offset - $selectedPeople->count()), $pageSize - $visiblePeople->count(), true),
            'selectedMembershipCounts' => $selectedPeople->countBy('membership'),
            'selectedExternalCount' => count($selectedExternal),
            'selectedCount' => $selectedCount + $this->organizationCount(),
            'selectedPage' => $selectedPage,
            'selectedLastPage' => $selectedLastPage,
            'recipientLimit' => $showRecipients || ($showOptions && $this->bulkStep === 3) ? $this->recipientLimit() : null,
            'configuredSignatories' => $showSignatories && in_array('configured', $sources, true)
                ? $signatoryService->registryConfigured($schoolId, $this->registry['administration_type'] ?? '') : [],
            'memberSignatories' => $showSignatories && in_array('member', $sources, true)
                ? $signatoryService->registryMembers($schoolId)->sortByDesc(fn (array $member): bool => in_array($member['key'], $memberReferences, true))
                    ->filter(fn (array $member): bool => in_array($member['key'], $memberReferences, true)
                        || $signatorySearch === '' || str_contains(mb_strtolower($member['name']), $signatorySearch))->take(100)
                : collect(),
            'bulkClassrooms' => $showRecipients ? Classroom::query()->where('school_id', $schoolId)->where('is_active', true)->orderBy('name')->pluck('name', 'id') : collect(),
            'bulkLevels' => $showRecipients ? ScoutLevel::query()->orderBy('sort_order')->pluck('name', 'id') : collect(),
            'bulkUnits' => $showRecipients ? ScoutUnit::query()->where('school_id', $schoolId)->where('is_active', true)->orderBy('name')->pluck('name', 'id') : collect(),
            'bulkGroups' => $showRecipients ? ScoutGroup::query()->where('school_id', $schoolId)->orderBy('name')->pluck('name', 'id') : collect(),
            'bulkActivities' => $showRecipients ? Activity::query()->where('school_id', $schoolId)->whereHas('registrations')->latest('start_at')->pluck('title', 'id') : collect(),
            'batches' => $this->showBatches && auth()->user()->can('report_verifications.manage')
                ? DocumentBatch::query()->where('school_id', $schoolId)->withCount(['documents' => fn (Builder $query) => $query->where('school_id', $schoolId)])
                    ->latest('id')->paginate(10, pageName: 'batchesPage')
                : null,
        ]);
    }
}
