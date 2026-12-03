<div class="space-y-4">
    @if ($bulkStep === 2)
        <flux:heading size="lg">Penerbitan Massal · Pilih Penerima</flux:heading>
        @include('livewire.reports.published-documents.recipient-selector')
        <div class="flex justify-end gap-2">
            <flux:button wire:click="previousBulkStep">Kembali</flux:button>
            <flux:button variant="primary" wire:click="nextBulkStep">Tinjau Penerima</flux:button>
        </div>
    @else
        <flux:heading size="lg">Penerbitan Massal · Tinjau dan Konfirmasi</flux:heading>
        <div class="space-y-1 text-sm">
            <p class="font-semibold">{{ $registry['title'] }}</p>
            <p>{{ $letterTypes->firstWhere('id', $registry['type_id'] ?? null)?->name }} · {{ $registry['document_date'] ?? '' }} · {{ \App\Enums\ScoutAdministrationType::tryFrom($registry['administration_type'] ?? '')?->label() }}</p>
            @if ($activityTitle = $registryActivities->get($registry['activity_id'] ?? null))
                <p>Kegiatan {{ $activityTitle }}</p>
            @endif
            <p>{{ $bulkPreviewCount }} penerima · {{ $bulkMode === 'collective' ? '1 dokumen kolektif untuk '.$bulkGroupName : $bulkPreviewCount.' dokumen perorangan' }}</p>
            <p class="text-zinc-500">Batas mode {{ $bulkMode === 'collective' ? 'kolektif' : 'perorangan' }} {{ number_format($recipientLimit, 0, ',', '.') }} penerima.</p>
            @foreach ($signatoryPreview as $signatory)
                <p>{{ $signatory['name'] }} · {{ $signatory['position'] }}</p>
            @endforeach
            <p class="text-zinc-500">Nomor dialokasikan sesuai pengaturan Persuratan saat reservasi atau penerbitan.</p>
        </div>
        @if ($bulkPreviewCount > count($bulkPreview))
            <p class="text-sm text-zinc-500">Pratinjau menampilkan {{ count($bulkPreview) }} dari {{ $bulkPreviewCount }} penerima. Kembali ke pemilihan untuk melihat semua penerima.</p>
        @endif
        <div class="max-h-64 overflow-auto">
            <table class="w-full text-left text-sm">
                <thead><tr><th class="p-2">Nama</th><th class="p-2">Jenis penerima</th><th class="p-2">Golongan / kelas / satuan</th></tr></thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                    @foreach ($bulkPreview as $recipient)
                        <tr wire:key="bulk-preview-{{ $loop->index }}">
                            <td class="p-2">{{ $recipient['name'] }}</td>
                            <td class="p-2">{{ $recipient['type'] === 'registered' ? 'Terdaftar' : 'Eksternal' }}</td>
                            <td class="p-2">{{ implode(' · ', array_filter([$recipient['scout_level'] ?? null, $recipient['class_name'] ?? null, $recipient['unit_name'] ?? null])) ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <flux:error name="registry" />
        <flux:error name="registry.type_id" />
        <flux:error name="registry.activity_id" />
        <flux:error name="bulkPersonIds" />
        <flux:error name="bulkExternalNames" />
        @foreach ($errors->get('signatories.*') as $messages)
            @foreach ($messages as $message)
                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
            @endforeach
        @endforeach
        <div class="flex flex-wrap justify-end gap-2">
            <flux:button wire:click="previousBulkStep">Kembali</flux:button>
            <flux:button wire:click="saveBulk('draft')" wire:loading.attr="disabled">Simpan Draft Batch</flux:button>
            <flux:button wire:click="saveBulk('reserved')" wire:loading.attr="disabled">Reservasi Nomor Massal</flux:button>
            <flux:button variant="primary" wire:click="saveBulk('issued')" wire:loading.attr="disabled" wire:confirm="Terbitkan seluruh dokumen dalam batch ini?">Terbitkan Seluruh Dokumen</flux:button>
        </div>
        <p wire:loading wire:target="saveBulk" role="status" class="text-sm text-zinc-500">Batch sedang diproses…</p>
    @endif
</div>
