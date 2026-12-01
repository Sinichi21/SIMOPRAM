<fieldset class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
    <legend class="font-semibold">Penandatangan Dokumen</legend>
    @foreach ($signatories as $index => $signatory)
        @php($source = $signatory['source'] ?? 'manual')
        <div wire:key="registry-signatory-{{ $index }}" class="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
            <flux:select label="Sumber penandatangan" wire:model.live="signatories.{{ $index }}.source">
                <flux:select.option value="configured">Pengaturan sekolah / gugus depan</flux:select.option>
                <flux:select.option value="member">Keanggotaan / akun SIMPRAM</flux:select.option>
                <flux:select.option value="manual">Input manual</flux:select.option>
            </flux:select>
            @if ($source === 'configured')
                @if ($configuredSignatories === [])
                    <p class="text-sm text-zinc-500">Belum ada pejabat yang tersedia. Pilih akun atau input manual.</p>
                @else
                    <flux:select label="Pejabat penandatangan" wire:model.live="signatories.{{ $index }}.reference" placeholder="Pilih pejabat">
                        @foreach ($configuredSignatories as $slot => $officer)
                            <flux:select.option value="{{ $slot }}">{{ $officer['name'] }} · {{ $officer['position'] ?: 'Jabatan belum diisi' }}{{ $slot === 'issuer' ? ' (default penerbit)' : '' }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @if (isset($configuredSignatories[$signatory['reference'] ?? '']))
                        <flux:input label="Nama sesuai pengaturan" :value="$configuredSignatories[$signatory['reference']]['name']" readonly />
                    @endif
                @endif
            @elseif ($source === 'member')
                <flux:input label="Cari anggota atau akun" wire:model.live.debounce.300ms="signatorySearch" />
                <flux:select label="Anggota penandatangan" wire:model="signatories.{{ $index }}.reference" placeholder="Pilih anggota">
                    @foreach ($memberSignatories as $member)
                        <flux:select.option value="{{ $member['key'] }}">{{ $member['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>
            @else
                <flux:input label="Nama lengkap penandatangan" wire:model="signatories.{{ $index }}.name" />
            @endif
            <flux:error name="signatories.{{ $index }}.reference" />
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:input label="Jabatan pada dokumen" wire:model="signatories.{{ $index }}.position" :placeholder="$source === 'configured' ? ($configuredSignatories[$signatory['reference'] ?? '']['position'] ?? 'Jabatan dari pengaturan') : null" />
                <flux:input label="Instansi (opsional)" wire:model="signatories.{{ $index }}.institution" />
            </div>
            @if (count($signatories) > 1)
                <div class="flex flex-wrap gap-2">
                    @unless ($loop->first)
                        <flux:button type="button" size="sm" wire:click="editSignatory('up', {{ $index }})">Naik</flux:button>
                    @endunless
                    @unless ($loop->last)
                        <flux:button type="button" size="sm" wire:click="editSignatory('down', {{ $index }})">Turun</flux:button>
                    @endunless
                    <flux:button type="button" size="sm" variant="ghost" wire:click="editSignatory('remove', {{ $index }})">Hapus</flux:button>
                </div>
            @endif
        </div>
    @endforeach
    <flux:error name="signatories" />
    @if (count($signatories) < 10)
        <flux:button type="button" size="sm" wire:click="editSignatory('add')">Tambah Penandatangan</flux:button>
    @endif
    <p class="text-sm text-zinc-500">Nama dan jabatan disimpan sebagai data historis dokumen.</p>
</fieldset>
