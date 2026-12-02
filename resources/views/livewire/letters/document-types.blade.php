<div class="space-y-5">
    <header class="app-page-heading">
        <h1 class="text-2xl">Master Jenis Dokumen</h1>
    </header>

    @if (session('status'))
        <p role="status" class="text-sm font-medium text-emerald-800 dark:text-emerald-300">{{ session('status') }}</p>
    @endif

    @if ($editingId !== null || auth()->user()->can('document_types.create'))
        <form wire:submit="save" class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5 dark:bg-zinc-900">
            <flux:heading>{{ $editingId !== null ? 'Edit jenis dokumen' : 'Tambah jenis dokumen' }}</flux:heading>
            <div class="flex flex-wrap items-end gap-3">
                <div class="min-w-48 flex-1">
                    <flux:input label="Nama jenis dokumen" wire:model="newDocumentType" maxlength="120" required />
                </div>
                @if ($editingId !== null)
                    <flux:switch label="Jenis aktif" wire:model="active" />
                    <flux:button type="button" wire:click="cancel">Batal</flux:button>
                @elseif (auth()->user()->isSuperAdmin() && $schoolId !== null)
                    <flux:switch label="Jenis global" wire:model="global" />
                @endif
                <flux:button type="submit" variant="primary">{{ $editingId !== null ? 'Simpan perubahan' : 'Tambah jenis' }}</flux:button>
            </div>
        </form>
    @endif

    <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:bg-zinc-900">
        <div class="grid gap-3 sm:grid-cols-3">
            <flux:input label="Cari jenis dokumen" wire:model.live.debounce.300ms="search" placeholder="Nama atau kode" />
            @if ($schoolId !== null)
                <flux:select label="Lingkup" wire:model.live="scope">
                    <flux:select.option value="">Semua lingkup</flux:select.option>
                    <flux:select.option value="global">Global</flux:select.option>
                    <flux:select.option value="school">Sekolah aktif</flux:select.option>
                </flux:select>
            @endif
            <flux:select label="Status" wire:model.live="status">
                <flux:select.option value="">Semua status</flux:select.option>
                <flux:select.option value="active">Aktif</flux:select.option>
                <flux:select.option value="inactive">Nonaktif</flux:select.option>
            </flux:select>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left">
                <thead><tr><th>Kode</th><th>Jenis dokumen</th><th>Lingkup</th><th>Status</th><th>Referensi</th><th>Aksi</th></tr></thead>
                <tbody>
                    @forelse ($types as $type)
                        <tr wire:key="document-type-{{ $type->id }}">
                            <td class="font-mono">{{ $type->code }}</td>
                            <td>{{ $type->name }}</td>
                            <td>{{ $type->school_id === null ? 'Global' : 'Sekolah aktif' }}</td>
                            <td><flux:badge size="sm" :color="$type->is_active ? 'green' : 'zinc'">{{ $type->is_active ? 'Aktif' : 'Nonaktif' }}</flux:badge></td>
                            <td>{{ $type->letters_count + $type->templates_count + $type->registered_documents_count }}</td>
                            <td>
                                @if (auth()->user()->can('document_types.update') && ($type->school_id !== null || auth()->user()->isSuperAdmin()))
                                    <flux:button size="sm" wire:click="edit({{ $type->id }})">Edit</flux:button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6">Tidak ada jenis dokumen yang cocok.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $types->links() }}
    </section>
</div>
