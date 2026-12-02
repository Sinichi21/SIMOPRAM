<?php

namespace App\Livewire\Reports;

use App\Models\Classroom;
use App\Models\ReportVerification;
use App\Models\ScoutGroup;
use App\Models\ScoutLevel;
use App\Models\ScoutUnit;
use App\Services\BulkDocumentRegistry;
use App\Services\RegistryDocumentRevision;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class DocumentRevision extends Component
{
    use WithPagination;

    #[Locked]
    public string $code;

    #[Locked]
    public bool $reviewed = false;

    public string $mode = 'add';

    public string $search = '';

    public string $level = '';

    public string $classroom = '';

    public string $unit = '';

    public string $group = '';

    public string $membership = '';

    public array $added = [];

    public array $removed = [];

    public array $corrected = [];

    public string $newTitle = '';

    public string $reason = '';

    public string $summary = '';

    public function mount(string $code): void
    {
        $this->code = $code;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['mode', 'search', 'level', 'classroom', 'unit', 'group', 'membership'], true)) {
            $this->resetPage();
        } else {
            $this->reviewed = false;
        }
    }

    public function review(): void
    {
        $this->document();
        $this->validateChanges();
        $this->reviewed = true;
    }

    public function edit(): void
    {
        $this->reviewed = false;
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'level', 'classroom', 'unit', 'group', 'membership');
        $this->resetPage();
    }

    public function selectResults(BulkDocumentRegistry $registry, bool $pageOnly = false): void
    {
        $document = $this->document();
        $registered = $this->registered($document);
        if ($this->mode === 'add') {
            $query = $this->candidateQuery($registry, $registered);
            $matches = ($pageOnly ? $query->forPage($this->getPage(), 10) : $query->limit(101))->get()
                ->map(fn (object $recipient) => $recipient->identity_type.':'.$recipient->identity_id)->all();
            $selected = array_values(array_unique([...$this->added, ...$matches]));
            if (count($selected) > 100) {
                throw ValidationException::withMessages(['added' => 'Persempit filter. Maksimal 100 anggota dapat dipilih.']);
            }
            $this->added = $selected;
        } elseif ($this->mode === 'remove') {
            $matches = $this->filteredSnapshot($registered)->keys()->all();
            $this->removed = array_values(array_unique([...$this->removed, ...$matches]));
        }
        $this->reviewed = false;
    }

    public function submit(RegistryDocumentRevision $service): void
    {
        abort_unless($this->reviewed, 422);
        $this->document();
        $data = $this->validateChanges();
        $revision = $service->proposeChanges($this->code, $data['added'], $data['removed'],
            array_filter($data['corrected'], fn (?string $name) => filled($name)), filled($data['newTitle']) ? $data['newTitle'] : null,
            $data['reason'], $data['summary']);
        session()->flash('status', 'Revisi diajukan untuk persetujuan.');
        $this->redirectRoute('reports.published-documents.show', ['code' => $revision->code]);
    }

    private function validateChanges(): array
    {
        return $this->validate([
            'added' => ['array', 'max:100'], 'added.*' => ['string', 'regex:/^(person|student|coach):[1-9][0-9]*$/D'],
            'removed' => ['array', 'max:100'], 'removed.*' => ['string', 'regex:/^(person|student|coach):[1-9][0-9]*$/D'],
            'corrected' => ['array', 'max:100'], 'corrected.*' => ['nullable', 'string', 'max:255'],
            'newTitle' => ['nullable', 'string', 'max:255'], 'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'summary' => ['required', 'string', 'min:5', 'max:255'],
        ]);
    }

    private function document(): ReportVerification
    {
        abort_unless(auth()->user()?->can('report_verifications.view') && auth()->user()?->can('report_verifications.manage'), 403);
        abort_unless($schoolId = app(SchoolContext::class)->id(), 409);
        $document = ReportVerification::query()->where('code', $this->code)->where('school_id', $schoolId)
            ->where('registry_status', 'issued')->where('document_type', 'external')->firstOrFail();
        abort_if($document->isRevoked(), 409);

        return $document;
    }

    private function registered(ReportVerification $document): Collection
    {
        return collect($document->metadata['recipients'] ?? [])->filter(fn (array $recipient) => isset($recipient['identity_type'], $recipient['identity_id']))
            ->keyBy(fn (array $recipient) => $recipient['identity_type'].':'.$recipient['identity_id']);
    }

    private function candidateQuery(BulkDocumentRegistry $registry, Collection $registered): Builder
    {
        $query = $registry->recipientCandidates(search: $this->search, classroomId: (int) $this->classroom ?: null,
            levelId: (int) $this->level ?: null, unitId: (int) $this->unit ?: null, groupId: (int) $this->group ?: null,
            membership: $this->membership);
        foreach ($registered as $recipient) {
            $query->whereNot(fn (Builder $candidate) => $candidate->where('identity_type', $recipient['identity_type'])
                ->where('identity_id', $recipient['identity_id']));
        }

        return $query;
    }

    private function filteredSnapshot(Collection $registered): Collection
    {
        $level = ctype_digit($this->level) ? ScoutLevel::query()->find($this->level)?->name : null;

        return $registered->filter(fn (array $recipient) => str_contains(mb_strtolower($recipient['name']), mb_strtolower(trim($this->search)))
            && ($level === null || ($recipient['scout_level'] ?? '') === $level));
    }

    public function render(BulkDocumentRegistry $registry): View
    {
        $document = $this->document();
        $snapshot = collect($document->metadata['recipients'] ?? []);
        $registered = $this->registered($document);
        $collective = ($document->metadata['recipient_mode'] ?? ($snapshot->count() > 1 ? 'collective' : 'individual')) === 'collective';
        $levels = ScoutLevel::query()->orderBy('name')->pluck('name', 'id');
        $showAdd = $collective && $this->mode === 'add' && ! $this->reviewed;
        $candidates = $showAdd ? $this->candidateQuery($registry, $registered)->paginate(10) : null;
        $filtered = $this->filteredSnapshot($registered);
        $addedNames = $this->reviewed && $this->added !== [] ? $registry->recipients($this->added, '') : [];
        $filters = $showAdd ? [
            'classroom' => ['Kelas', Classroom::query()->where('school_id', $document->school_id)->where('is_active', true)->orderBy('name')->pluck('name', 'id')],
            'unit' => ['Satuan', ScoutUnit::query()->where('school_id', $document->school_id)->where('is_active', true)->orderBy('name')->pluck('name', 'id')],
            'group' => ['Grup', ScoutGroup::query()->where('school_id', $document->school_id)->orderBy('name')->pluck('name', 'id')],
            'membership' => ['Jenis anggota', ['student' => 'Siswa', 'coach' => 'Pembina']],
        ] : [];

        return view('livewire.reports.document-revision', compact('document', 'snapshot', 'registered', 'collective', 'levels', 'candidates', 'filtered', 'addedNames', 'filters'))
            ->layout('layouts.app', ['title' => 'Revisi Dokumen']);
    }
}
