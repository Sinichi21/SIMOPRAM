<x-layouts::app :title="$entity === 'prestasi' ? 'Pilih Prestasi Anggota' : 'Pilih Penerima Tambahan'">
    <div class="mx-auto max-w-3xl space-y-4">
        <a wire:navigate href="{{ route('reports.published-documents.show', $document->code) }}" class="text-sm text-zinc-600 dark:text-zinc-400">← Detail Dokumen Terbit</a>
        <flux:heading size="xl">{{ $entity === 'prestasi' ? 'Hubungkan Prestasi Anggota' : 'Terbitkan Dokumen Tambahan' }}</flux:heading>
        <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ $document->document_number }} · {{ $document->publicTitle() }}</p>
        <form method="GET" class="flex flex-wrap items-end gap-2">
            <flux:input class="min-w-56 flex-1" name="search" type="search" :value="$search" :label="$entity === 'prestasi' ? 'Cari nama prestasi' : 'Cari nama penerima'" maxlength="100" />
            <flux:button type="submit" icon="magnifying-glass">Cari</flux:button>
        </form>
        <form method="POST" class="space-y-3" action="{{ route($entity === 'prestasi' ? 'reports.published-documents.achievement.store' : 'reports.published-documents.batch-recipient.store', $document->code) }}">
            @csrf
            <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-800">
                <table class="w-full text-left text-sm">
                    <thead><tr><th scope="col" class="p-3">Nama</th><th scope="col" class="p-3">Keterangan</th></tr></thead>
                    <tbody>
                        @forelse ($options as $option)
                            <tr class="border-t border-zinc-200 dark:border-zinc-800">
                                <td class="p-3"><label class="flex items-center gap-2"><input type="radio" name="{{ $entity === 'prestasi' ? 'achievement_id' : 'identity' }}" value="{{ $option['id'] }}" required> {{ $option['label'] }}</label></td>
                                <td class="p-3">{{ $option['context'] ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="2" class="p-4 text-zinc-500">Tidak ada hasil yang sesuai.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($options->isNotEmpty())
                <flux:button type="submit" variant="primary">{{ $entity === 'prestasi' ? 'Hubungkan Prestasi' : 'Terbitkan Dokumen Tambahan' }}</flux:button>
            @endif
        </form>
        {{ $options->links() }}
    </div>
</x-layouts::app>
