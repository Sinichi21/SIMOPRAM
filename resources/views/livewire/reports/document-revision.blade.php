<div class="mx-auto max-w-4xl space-y-4">
    <a wire:navigate href="{{ route('reports.published-documents.show', $document->code) }}" class="text-sm text-zinc-600 dark:text-zinc-400">← Detail Dokumen Terbit</a>
    <flux:heading size="xl">Revisi Dokumen</flux:heading>
    <section class="rounded-xl bg-zinc-100 p-4 dark:bg-zinc-900">
        <p class="font-semibold">{{ $document->publicTitle() }}</p>
        <p class="text-sm">{{ $document->document_number }} · Versi dasar {{ $document->revision ?? 1 }}</p>
    </section>
    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
        @foreach (['Awal' => $snapshot->count(), 'Tambah' => count($added), 'Keluar' => count($removed), 'Akhir' => $snapshot->count() + count($added) - count($removed)] as $label => $value)
            <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800"><dt class="text-xs text-zinc-500">{{ $label }}</dt><dd class="font-semibold">{{ $value }}</dd></div>
        @endforeach
    </dl>
    @if ($collective)
        <p class="text-sm text-zinc-600 dark:text-zinc-400">Kolektif · {{ $snapshot->count() + count($added) - count($removed) }} dari {{ number_format($recipientLimit, 0, ',', '.') }} penerima</p>
    @endif
    @if ($errors->any())
        <flux:callout color="red" :heading="$errors->first()" />
    @endif
    @if ($reviewed)
        <section class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-800">
            <flux:heading size="lg">Tinjau Perubahan</flux:heading>
            <p class="text-sm">Nomor dokumen tetap. Versi baru mendapat QR setelah disetujui oleh super admin lain.</p>
            <ul class="space-y-1 text-sm">
                @foreach ($addedNames as $recipient)
                    <li>Ditambahkan · {{ $recipient['name'] }}</li>
                @endforeach
                @foreach ($removed as $key)
                    <li>Dikeluarkan · {{ $registered->get($key)['name'] ?? '—' }}</li>
                @endforeach
                @foreach (array_filter($corrected) as $key => $name)
                    <li>Dikoreksi · {{ $registered->get($key)['name'] ?? '—' }} → {{ $name }}</li>
                @endforeach
                @if (filled($newTitle))
                    <li>Judul · {{ $newTitle }}</li>
                @endif
            </ul>
            <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ $summary }}</p>
            <div class="flex flex-wrap gap-2">
                <flux:button wire:click="edit">Kembali Mengedit</flux:button>
                <flux:button variant="primary" wire:click="submit" wire:loading.attr="disabled">Ajukan Revisi</flux:button>
            </div>
        </section>
    @else
        <div class="flex flex-wrap gap-2" aria-label="Perubahan penerima">
            @if ($collective)
                <flux:button :variant="$mode === 'add' ? 'filled' : 'ghost'" wire:click="$set('mode', 'add')">Tambahkan</flux:button>
                <flux:button :variant="$mode === 'remove' ? 'filled' : 'ghost'" wire:click="$set('mode', 'remove')">Keluarkan</flux:button>
            @endif
            <flux:button :variant="$mode === 'correct' ? 'filled' : 'ghost'" wire:click="$set('mode', 'correct')">Koreksi Nama</flux:button>
        </div>
        @if ($collective || $mode === 'correct')
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:input type="search" label="Nama penerima" placeholder="Cari nama anggota…" wire:model.live.debounce.300ms="search" />
                <flux:select label="Golongan" wire:model.live="level">
                    <flux:select.option value="">Semua golongan</flux:select.option>
                    @foreach ($levels as $id => $name)
                        <flux:select.option value="{{ $id }}">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>
                @foreach ($filters as $field => [$label, $options])
                    <flux:select :label="$label" wire:model.live="{{ $field }}">
                        <flux:select.option value="">Semua</flux:select.option>
                        @foreach ($options as $id => $name)
                            <flux:select.option value="{{ $id }}">{{ $name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-2">
                <flux:button size="sm" wire:click="resetFilters">Reset Filter</flux:button>
                @if ($mode !== 'correct')
                    <flux:button size="sm" wire:click="selectResults(true)">Pilih Halaman Ini</flux:button>
                    <flux:button size="sm" wire:click="selectResults">Pilih Semua Hasil Filter</flux:button>
                @endif
            </div>
            <div class="overflow-auto rounded-xl border border-zinc-200 dark:border-zinc-800">
                <table class="w-full text-left text-sm">
                    <thead><tr><th scope="col" class="p-3">Nama penerima</th><th scope="col" class="p-3">Golongan</th><th scope="col" class="p-3">Kelas / satuan</th></tr></thead>
                    <tbody>
                        @forelse ($candidates ?? $filtered as $key => $candidate)
                            @php
                                $key = $candidates ? $candidate->identity_type.':'.$candidate->identity_id : $key;
                                $name = $candidates ? $candidate->name : $candidate['name'];
                            @endphp
                            <tr wire:key="{{ $mode }}-{{ $key }}" class="border-t border-zinc-200 dark:border-zinc-800">
                                <td class="p-3">
                                    @if ($mode === 'correct')
                                        <flux:input size="sm" :label="$name" placeholder="Nama setelah koreksi" wire:model="corrected.{{ $key }}" />
                                    @else
                                        <label class="flex items-center gap-2"><input type="checkbox" value="{{ $key }}" wire:model.live="{{ $mode === 'add' ? 'added' : 'removed' }}"> {{ $name }}</label>
                                    @endif
                                </td>
                                <td class="p-3">{{ $candidates ? ($candidate->level_name ?? '—') : ($candidate['scout_level'] ?? '—') }}</td>
                                <td class="p-3">{{ $candidates ? ($candidate->class_name ?? $candidate->unit_name ?? '—') : ($candidate['class_name'] ?? $candidate['unit_name'] ?? '—') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="p-4 text-zinc-500">Tidak ada penerima yang sesuai.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ ($candidates ?? $filtered)->links() }}
        @endif
        <form wire:submit="review" class="grid gap-3">
            <flux:input wire:model="newTitle" label="Judul baru (opsional)" maxlength="255" />
            <flux:textarea wire:model="reason" label="Alasan revisi internal" required maxlength="2000" />
            <flux:textarea wire:model="summary" label="Ringkasan publik tanpa data pribadi" required maxlength="255" />
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled">Tinjau Dampak Revisi</flux:button>
        </form>
    @endif
</div>
