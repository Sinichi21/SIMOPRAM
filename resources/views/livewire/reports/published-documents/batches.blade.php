<section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
    <flux:heading size="lg">Daftar Batch</flux:heading>
    <flux:error name="bulkBatch" />
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="text-zinc-500">
                <tr><th class="p-2">Batch</th><th class="p-2">Mode</th><th class="p-2">Dokumen</th><th class="p-2">Status</th><th class="p-2">Aksi</th></tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                @forelse ($batches as $batch)
                    <tr wire:key="document-batch-{{ $batch->id }}">
                        <td class="p-2"><strong>{{ $batch->title }}</strong><div class="text-xs text-zinc-500">Batch #{{ $batch->id }} · {{ $batch->created_at->format('d/m/Y') }}</div></td>
                        <td class="p-2">{{ $batch->mode === 'collective' ? 'Kolektif' : 'Perorangan' }}</td>
                        <td class="p-2">{{ $batch->documents_count }}</td>
                        <td class="p-2">{{ match ($batch->status) { 'reserved' => 'Reservasi', 'issued' => 'Terbit', 'cancelled' => 'Dibatalkan', default => 'Draft' } }}</td>
                        <td class="p-2">
                            <div class="flex flex-wrap items-start gap-2">
                                <flux:button size="sm" wire:click="filterBatch({{ $batch->id }})">Lihat Dokumen</flux:button>
                                @can('reports.export')
                                    @if (in_array($batch->status, ['reserved', 'issued'], true))
                                        <flux:button size="sm" target="_blank" rel="noopener noreferrer" :href="route('reports.published-documents.batch-export', ['batchId' => $batch->id, 'format' => 'csv', 'review' => 1])">Ekspor CSV</flux:button>
                                        <flux:button size="sm" target="_blank" rel="noopener noreferrer" :href="route('reports.published-documents.batch-export', ['batchId' => $batch->id, 'format' => 'xlsx', 'review' => 1])">Ekspor XLSX</flux:button>
                                        <flux:button size="sm" :href="route('reports.published-documents.batch-export', ['batchId' => $batch->id, 'format' => 'zip', 'download' => 1])">Unduh QR Massal</flux:button>
                                    @endif
                                @endcan
                                @if ($batch->status === 'draft')
                                    <flux:button size="sm" wire:click="processBatch({{ $batch->id }}, 'reserved')">Reservasi</flux:button>
                                @endif
                                @if (in_array($batch->status, ['draft', 'reserved'], true))
                                    <flux:button size="sm" variant="primary" wire:click="processBatch({{ $batch->id }}, 'issued')" wire:loading.attr="disabled" wire:confirm="Terbitkan seluruh dokumen dalam batch ini?">Terbitkan</flux:button>
                                    <details>
                                        <summary class="cursor-pointer px-2 py-1.5">Batalkan</summary>
                                        <div class="mt-2 w-56 space-y-2">
                                            <flux:textarea label="Alasan pembatalan" wire:model="bulkCancellationReason" rows="2" />
                                            <flux:button size="sm" variant="danger" wire:click="processBatch({{ $batch->id }}, 'cancelled')">Konfirmasi pembatalan</flux:button>
                                        </div>
                                    </details>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-4 text-center text-zinc-500">Belum ada batch penerbitan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p wire:loading wire:target="processBatch" role="status" class="text-sm text-zinc-500">Batch sedang diproses…</p>
    {{ $batches->links() }}
</section>
