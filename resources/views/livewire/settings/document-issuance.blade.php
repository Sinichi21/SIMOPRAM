<section class="mx-auto max-w-3xl space-y-4 p-6">
    <flux:heading size="xl">Pengaturan Sistem</flux:heading>
    <flux:heading>Penerbitan Dokumen</flux:heading>
    <form wire:submit="save" class="space-y-4">
        <flux:input type="number" min="1" :max="\App\Services\DocumentIssuanceLimits::MAX_COLLECTIVE"
            label="Maksimal penerima dokumen kolektif" wire:model="limits.collective" />
        <flux:input type="number" min="1" :max="\App\Services\DocumentIssuanceLimits::MAX_INDIVIDUAL"
            label="Maksimal dokumen perorangan per batch" wire:model="limits.individual" />
        <flux:input type="number" min="1" :max="\App\Services\DocumentIssuanceLimits::MAX_INDIVIDUAL"
            label="Jumlah dokumen per chunk pemrosesan" wire:model="limits.chunk_size" />
        <flux:button type="submit" variant="primary">Simpan pengaturan</flux:button>
        @if (session('status'))
            <p role="status" class="text-sm">{{ session('status') }}</p>
        @endif
    </form>
</section>
