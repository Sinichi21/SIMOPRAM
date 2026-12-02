<?php

namespace App\Livewire\Letters;

use App\Models\LetterType;
use App\Services\LetterAdministrationBootstrapService;
use App\Services\LetterTypeCatalog;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class DocumentTypes extends Component
{
    use WithPagination;

    public string $search = '';

    public string $scope = '';

    public string $status = '';

    public string $newDocumentType = '';

    public bool $global = false;

    public bool $active = true;

    #[Locked]
    public ?int $editingId = null;

    public function mount(LetterAdministrationBootstrapService $bootstrap): void
    {
        $schoolId = $this->schoolId();
        if ($schoolId !== null) {
            $bootstrap->ensureForSchool($schoolId);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'scope', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function edit(int $id, LetterTypeCatalog $catalog): void
    {
        $this->schoolId();
        $type = $catalog->editable($id);
        $this->editingId = $type->id;
        $this->newDocumentType = $type->name;
        $this->active = $type->is_active;
        $this->resetValidation();
    }

    public function cancel(): void
    {
        $this->reset('editingId', 'newDocumentType', 'global', 'active');
        $this->resetValidation();
    }

    public function save(LetterTypeCatalog $catalog): void
    {
        $schoolId = $this->schoolId();
        if ($this->editingId !== null) {
            $catalog->update($this->editingId, $this->newDocumentType, $this->active);
        } else {
            $catalog->add($this->newDocumentType, $schoolId === null || $this->global);
        }

        $this->cancel();
        session()->flash('status', 'Jenis dokumen berhasil disimpan.');
    }

    private function schoolId(): ?int
    {
        abort_unless(auth()->user()?->can('document_types.view'), 403);
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId !== null || auth()->user()->isSuperAdmin(), 409, 'Pilih sekolah aktif terlebih dahulu.');

        return $schoolId;
    }

    public function render(): View
    {
        $schoolId = $this->schoolId();
        $usageScope = fn (Builder $query): Builder => $query->withoutGlobalScope('school')
            ->when($schoolId !== null, fn (Builder $query): Builder => $query->where('school_id', $schoolId));

        $types = LetterType::query()->visibleTo($schoolId)
            ->when(trim($this->search) !== '', function (Builder $query): void {
                $term = '%'.trim($this->search).'%';
                $query->where(fn (Builder $match): Builder => $match->where('name', 'like', $term)->orWhere('code', 'like', $term));
            })
            ->when($this->scope === 'global', fn (Builder $query): Builder => $query->whereNull('school_id'))
            ->when($this->scope === 'school', fn (Builder $query): Builder => $query->whereNotNull('school_id'))
            ->when(in_array($this->status, ['active', 'inactive'], true), fn (Builder $query): Builder => $query->where('is_active', $this->status === 'active'))
            ->withCount(['letters' => $usageScope, 'templates' => $usageScope, 'registeredDocuments' => $usageScope])
            ->orderBy('name')->orderBy('id')->paginate(20);

        return view('livewire.letters.document-types', ['types' => $types, 'schoolId' => $schoolId]);
    }
}
