<?php

namespace App\Livewire\Settings;

use App\Services\DocumentIssuanceLimits;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class DocumentIssuance extends Component
{
    public array $limits = [];

    public function mount(DocumentIssuanceLimits $settings): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $this->limits = $settings->values();
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $validated = $this->validate([
            'limits.collective' => ['required', 'integer', 'min:1', 'max:'.DocumentIssuanceLimits::MAX_COLLECTIVE],
            'limits.individual' => ['required', 'integer', 'min:1', 'max:'.DocumentIssuanceLimits::MAX_INDIVIDUAL],
            'limits.chunk_size' => ['required', 'integer', 'min:1', 'max:'.DocumentIssuanceLimits::MAX_INDIVIDUAL],
        ]);
        DB::table('document_issuance_settings')->upsert([['id' => 1, ...$validated['limits']]], ['id'], ['collective', 'individual', 'chunk_size']);
        session()->flash('status', 'Batas penerbitan dokumen berhasil disimpan.');
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        return view('livewire.settings.document-issuance');
    }
}
