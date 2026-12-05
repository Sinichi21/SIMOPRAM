<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="lg">Pengaturan Publikasi Hasil</flux:heading>
        @if ($canPublish && $publicationItems !== [])
            <div class="flex flex-wrap gap-2">
                <flux:button size="sm" variant="primary" :data-autosave-confirm="$global ? null : (json_encode($forms->where('is_special', false)->map(fn ($form) => \App\Support\AutosaveChanges::scope('activity', $form->id))->values()))" wire:click="bulkPublication(true)" wire:confirm="Publikasikan semua hasil yang dipilih?">Publikasikan pilihan</flux:button>
                <flux:button size="sm" wire:click="bulkPublication(false)" wire:confirm="Sembunyikan semua hasil yang dipilih?">Sembunyikan pilihan</flux:button>
            </div>
        @endif
    </div>
    @if ($errors->any())
        <ul role="alert" class="list-disc ps-5 text-sm text-red-600 dark:text-red-400">
            @foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach
        </ul>
    @endif
    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead><tr>
                @if ($canPublish)<th scope="col">Pilih</th>@endif
                <th scope="col">Nama</th><th scope="col">Jenis hasil</th><th scope="col">Finalisasi</th>
                <th scope="col">Publikasi</th><th scope="col">Visibilitas</th><th scope="col">Waktu publikasi</th><th scope="col">Oleh</th><th scope="col">Aksi</th>
            </tr></thead>
            <tbody>
                @forelse ($publicationItems as $reference => $entry)
                    @php
                        $kind = $entry['kind'];
                        $isPublic = $entry['date']?->lte(now()) ?? false;
                        $levels = ['winners' => 'Hanya nama pemenang', 'rank' => 'Nama dan peringkat', 'score' => 'Peringkat dan nilai akhir'];
                        if ($kind === 'recap') $levels['forms'] = 'Rincian nilai per form';
                        $levels['criteria'] = 'Rincian nilai per kriteria';
                        if ($kind === 'awards') $levels = ['winners' => 'Hanya nama penerima'];
                        $school = $global ? null : app(\App\Support\SchoolContext::class)->school();
                        $scope = $global ? 'public.activities.' : 'schools.activities.';
                        $params = $global ? [$activity->id] : [$school, $activity->id];
                        $url = $kind === 'awards' ? route($scope.'show', $params).'#activity-awards' : route($scope.($kind === 'form' ? 'results' : 'recap'), [...$params, $entry['item']->id]);
                    @endphp
                    <tr wire:key="publication-{{ $reference }}">
                        @if ($canPublish)<td><flux:checkbox wire:model="selectedPublications" :value="$reference" :aria-label="'Pilih '.$entry['title'].' '.$kind" /></td>@endif
                        <td class="font-semibold">{{ $entry['title'] }}</td>
                        <td>{{ match ($kind) { 'form' => 'Per form', 'awards' => 'Penghargaan', default => 'Rekap gabungan' } }}</td>
                        <td>{{ $kind === 'form' ? ($entry['ready'] ? 'Nilai tersedia' : 'Belum lengkap') : ($entry['ready'] ? 'Final' : ($entry['item']->history && $entry['item']->snapshot === null ? 'Dalam koreksi' : 'Belum final')) }}</td>
                        <td><flux:badge size="sm" :color="$isPublic ? 'green' : 'zinc'">{{ $isPublic ? 'Publik' : 'Privat' }}</flux:badge></td>
                        <td class="min-w-52">
                            @if ($canPublish)
                                <div class="space-y-2">
                                    @if ($isPublic && $entry['stored'] === null)<p class="text-xs text-zinc-500">Aturan publikasi sebelumnya</p>@endif
                                    <flux:select wire:model="publicationSettings.{{ $reference }}.level" :aria-label="'Tingkat detail '.$entry['title']">
                                        @foreach ($levels as $value => $label)<flux:select.option :value="$value">{{ $label }}</flux:select.option>@endforeach
                                    </flux:select>
                                    @if ($kind !== 'awards')<flux:input type="number" min="1" wire:model="publicationSettings.{{ $reference }}.limit" placeholder="Semua peringkat" :aria-label="'Batas peringkat '.$entry['title']" />@endif
                                    <flux:checkbox wire:model="publicationSettings.{{ $reference }}.members" label="Tampilkan anggota kelompok" />
                                </div>
                            @else
                                {{ $levels[$entry['stored']['level'] ?? ''] ?? ($isPublic ? 'Aturan sebelumnya' : 'Hanya pemenang') }}
                            @endif
                        </td>
                        <td>{{ $entry['date']?->format('d/m/Y H:i') ?? '—' }}</td><td>{{ $entry['date'] ? ($publishers->get($entry['actor']) ?? '—') : '—' }}</td>
                        <td>
                            <div class="flex min-w-44 flex-wrap gap-1">
                                @if ($canPublish)
                                    <flux:button size="xs" wire:click="previewPublication('{{ $reference }}')">Pratinjau</flux:button>
                                    <flux:button size="xs" wire:click="applyPublication('{{ $reference }}')">Simpan visibilitas</flux:button>
                                    @if ($isPublic)
                                        <flux:button size="xs" wire:click="applyPublication('{{ $reference }}', false)" wire:confirm="Sembunyikan hasil ini?">Sembunyikan</flux:button>
                                    @else
                                        <flux:button size="xs" variant="primary" wire:click="applyPublication('{{ $reference }}', true)" :data-autosave-confirm="$global ? null : ($kind === 'form' ? json_encode([\App\Support\AutosaveChanges::scope('activity', $entry['item']->id)]) : json_encode($forms->where('is_special', false)->map(fn ($form) => \App\Support\AutosaveChanges::scope('activity', $form->id))->values()))" wire:confirm="Publikasikan hasil ini?">Publikasikan</flux:button>
                                    @endif
                                @endif
                                @if ($isPublic)
                                    <div x-data="{ copied: false, copying: false }" class="flex flex-wrap items-center gap-1">
                                        <flux:button size="xs" :href="$url" target="_blank" rel="noopener">Buka hasil</flux:button>
                                        <flux:button size="xs" x-on:click="if (navigator.clipboard) { navigator.clipboard.writeText(@js($url)).then(() => copied = true).catch(() => { copying = true; $nextTick(() => $refs.link.select()) }) } else { copying = true; $nextTick(() => $refs.link.select()) }"><span x-text="copied ? 'Tersalin' : 'Salin tautan'">Salin tautan</span></flux:button>
                                        <input x-cloak x-show="copying" x-ref="link" readonly aria-label="Tautan hasil" value="{{ $url }}" class="w-full rounded border px-2 py-1 text-xs">
                                    </div>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $canPublish ? 9 : 8 }}">Belum ada form atau rekap untuk dipublikasikan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($publicationPreview !== [])
        <section class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:heading>Pratinjau publik · {{ $publicationPreview['title'] }}</flux:heading>
            @if (isset($publicationPreview['awards']))
                <ul class="space-y-2">
                    @forelse ($publicationPreview['awards'] as $award)
                        <li><strong>{{ $award['name'] }}</strong>
                            @foreach ($award['winners'] as $winner)
                                <p>{{ $winner['name'] }} @if (! empty($winner['members'])) · {{ implode(', ', $winner['members']) }} @endif</p>
                            @endforeach
                        </li>
                    @empty
                        <li>Belum ada penghargaan final.</li>
                    @endforelse
                </ul>
            @else
                @include('landing.public-result-table', ['result' => $publicationPreview])
            @endif
        </section>
    @endif
</div>
