<div class="space-y-5">
    @php
        $canCreate = $global || auth()->user()->can('activity_assessments.create');
        $canUpdate = $global || auth()->user()->can('activity_assessments.update');
        $canPublish = $global || auth()->user()->can('activity_assessments.publish');
        $manageUrl = $global ? route('admin.public-assessments', ['activity' => $activity->id]) : route('activity-assessments.index', ['activity' => $activity->id]);
        $allRows = $formRows->flatten(1);
        $complete = $allRows->whereNotNull('score')->count();
        $completedForms = $formRows->filter(fn ($items) => $items !== [] && ! collect($items)->contains(fn ($row) => $row['score'] === null))->count();
    @endphp
    <header class="app-page-heading">
        <a href="{{ $global ? route('admin.public-assessments') : route('activity-assessments.index') }}" class="text-sm text-emerald-100 hover:underline" wire:navigate>Penilaian Kegiatan</a>
        <h1 class="mt-1 text-2xl">{{ $activity->title }}</h1>
    </header>
    <section class="space-y-5 rounded-xl border border-zinc-200 bg-white p-4 dark:bg-zinc-900 sm:p-6" aria-label="Penilaian">
        <dl class="grid grid-cols-2 gap-4 border-b border-zinc-200 pb-4 text-sm sm:grid-cols-4">
            <div><dt>Form</dt><dd class="text-xl font-semibold">{{ $forms->count() }}</dd><small>{{ $forms->where('status', 'published')->whereNull('archived_at')->count() }} aktif · {{ $forms->where('status', 'draft')->whereNull('archived_at')->count() }} draft</small></div>
            <div><dt>Peserta unik</dt><dd class="text-xl font-semibold">{{ $allRows->unique('identity')->count() }}</dd></div>
            <div><dt>Penugasan juri aktif</dt><dd class="text-xl font-semibold">{{ $forms->sum(fn ($form) => $form->judges->whereNull('revoked_at')->count()) }}</dd></div>
            <div><dt>Progres penilaian</dt><dd class="text-xl font-semibold">{{ $allRows->isEmpty() ? 0 : round(100 * $complete / $allRows->count()) }}%</dd><small>{{ $completedForms }}/{{ $forms->count() }} form selesai</small></div>
        </dl>
        <nav class="flex flex-wrap gap-2 border-b border-zinc-200 pb-3" aria-label="Tampilan penilaian">
            @foreach (['forms' => 'Daftar form', 'recaps' => 'Rekap gabungan', 'awards' => 'Penghargaan', 'publication' => 'Publikasi'] as $value => $label)
                <flux:button wire:click="$set('tab', '{{ $value }}')" size="sm" :variant="$tab === $value ? 'primary' : 'ghost'">{{ $label }}</flux:button>
            @endforeach
        </nav>
        <div wire:loading.delay role="status" class="text-sm text-zinc-600 dark:text-zinc-300">Memuat penilaian…</div>
        @error('workspace') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        @error('publication') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        @if ($tab === 'forms')
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="lg">Form Penilaian</flux:heading>
                @if ($canCreate)<flux:button variant="primary" icon="plus" :href="$manageUrl">Tambah form</flux:button>@endif
            </div>
            @if ($sourceActivities->isNotEmpty())
                <flux:select wire:model.live="formScope" label="Kegiatan asal">
                    <flux:select.option value="all">Kegiatan ini dan subkegiatan</flux:select.option>
                    <flux:select.option value="self">Hanya kegiatan ini</flux:select.option>
                    @foreach ($sourceActivities as $sourceActivity)
                        <flux:select.option :value="$sourceActivity->id">{{ $sourceActivity->title }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead><tr><th>Nama form</th><th>Kegiatan asal</th><th>Lingkup</th><th>Mode</th><th>Peserta</th><th>Juri</th><th>Progres</th><th>Finalisasi</th><th>Publikasi</th><th>Aksi</th></tr></thead>
                    <tbody>
                        @forelse ($visibleForms as $form)
                            @php
                                $count = count($formRows[$form->id]);
                                $done = collect($formRows[$form->id])->whereNotNull('score')->count();
                                $ownForm = $form->activity_id === $activity->id;
                                $formUrl = $global ? route('admin.public-assessments', ['activity' => $form->activity_id, 'form' => $form->id]) : route('activity-assessments.edit', $form->id);
                            @endphp
                            <tr wire:key="assessment-form-{{ $form->id }}">
                                <td class="font-semibold">{{ $form->title }}</td><td>{{ $form->activity?->title }}</td><td>{{ $ownForm ? 'Kegiatan ini' : 'Subkegiatan' }}</td>
                                <td>{{ $form->isTeam() ? 'Kelompok' : 'Individu' }}</td><td>{{ $count }}</td><td>{{ $form->judges->whereNull('revoked_at')->count() }}</td>
                                <td><span>{{ $done }}/{{ $count }}</span><progress class="block w-24 accent-emerald-600" value="{{ $done }}" max="{{ max(1, $count) }}" aria-label="Progres {{ $form->title }}"></progress></td>
                                <td>{{ $form->archived_at ? 'Arsip' : ($form->status === 'draft' ? 'Draft' : ($done && $done === $count ? 'Selesai' : ($done ? 'Berjalan' : 'Aktif'))) }}</td>
                                <td>{{ $form->results_published_at ? 'Dipublikasikan' : 'Internal' }}</td>
                                <td>
                                    @if (!$ownForm)
                                        <flux:button size="sm" :href="route($global ? 'admin.activity-assessment-workspace' : 'activity-assessments.workspace', $form->activity_id)" wire:navigate>Buka kegiatan asal</flux:button>
                                    @else
                                    <flux:dropdown>
                                        <flux:button size="sm" icon:trailing="chevron-down">Aksi</flux:button>
                                        <flux:menu>
                                            <flux:menu.item :href="$formUrl">{{ $form->archived_at ? 'Lihat form' : 'Detail, konfigurasi, peserta dan juri' }}</flux:menu.item>
                                            @if (! $global && auth()->user()->can('activity_assessments.score') && ! $form->archived_at)
                                                <flux:menu.item :href="route('activity-assessments.score', $form->id)">Input nilai / lihat hasil</flux:menu.item>
                                            @endif
                                            @if ($canCreate)<flux:menu.item wire:click="$set('duplicateId', {{ $form->id }})">Duplikat</flux:menu.item>@endif
                                            @if ($canUpdate && $form->is_special && $form->status === 'draft' && ! $form->archived_at && $form->judges->isEmpty())
                                                <flux:menu.item wire:click="selectImportForm({{ $form->id }})">Impor pendaftaran tervalidasi</flux:menu.item>
                                            @endif
                                            @if ($canPublish && $form->isPublished() && ! $form->archived_at)
                                                <flux:menu.item :data-autosave-confirm="! $form->results_published_at && ! $global ? json_encode([\App\Support\AutosaveChanges::scope('activity', $form->id)]) : null" wire:click="publishForm({{ $form->id }}, {{ $form->results_published_at ? 'false' : 'true' }})" wire:confirm="Ubah publikasi hasil form ini?">{{ $form->results_published_at ? 'Sembunyikan hasil' : 'Publikasikan hasil' }}</flux:menu.item>
                                            @endif
                                            @if ($canUpdate && ! $form->archived_at)
                                                <flux:menu.item wire:click="archive({{ $form->id }})" wire:confirm="Tandai form ini sebagai arsip internal?">Arsipkan</flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="10">Belum ada form untuk kegiatan ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($duplicateId && $canCreate)
                <form wire:submit="duplicate" class="space-y-3 rounded-xl border border-zinc-200 p-4">
                    <flux:heading>Duplikat {{ $forms->firstWhere('id', $duplicateId)?->title }}</flux:heading>
                    <flux:input label="Nama form baru" wire:model="duplicateTitle" required />
                    <div class="flex flex-wrap gap-4">
                        <flux:checkbox wire:model="copyInformation" label="Deskripsi dan faktor" />
                        <flux:checkbox wire:model="copyCriteria" label="Kriteria dan bobot" />
                        <flux:checkbox wire:model="copyRoster" label="Peserta" />
                    </div>
                    <flux:button type="submit" variant="primary">Buat draft</flux:button>
                    <flux:button type="button" wire:click="$set('duplicateId', null)">Batal</flux:button>
                </form>
            @endif
            @if ($canUpdate && $ownForms->count() > 1)
                <form wire:submit="copyParticipants" class="flex flex-wrap items-end gap-3">
                    <flux:select label="Salin peserta dari" wire:model="rosterSource" placeholder="Pilih form">
                        @foreach ($ownForms as $form)<flux:select.option :value="$form->id">{{ $form->title }}</flux:select.option>@endforeach
                    </flux:select>
                    <flux:select label="Form tujuan" wire:model="rosterDestination" placeholder="Pilih draft">
                        @foreach ($ownForms->where('status', 'draft')->whereNull('archived_at') as $form)<flux:select.option :value="$form->id">{{ $form->title }}</flux:select.option>@endforeach
                    </flux:select>
                    <flux:button type="submit">Salin daftar peserta</flux:button>
                </form>
            @endif
            @if ($importForm && $canUpdate)
                <form wire:submit="importParticipants" class="space-y-3 rounded-xl border border-zinc-200 p-4">
                    <flux:heading>Peserta untuk {{ $importForm->title }}</flux:heading>
                    @if ($entries->isNotEmpty())
                        <flux:select wire:model="entryIds" label="Pendaftaran tervalidasi" multiple>
                            @foreach ($entries as $entry)<flux:select.option :value="$entry->id">{{ $entry->name }} · #{{ $entry->id }}</flux:select.option>@endforeach
                        </flux:select>
                        <p class="text-sm">Kosongkan pilihan untuk mengimpor semua pendaftaran yang sesuai.</p>
                        <flux:button type="submit" wire:confirm="Tambahkan pendaftaran sesuai pilihan ke form?">Impor peserta</flux:button>
                    @else
                        <p class="text-sm">Belum ada pendaftaran tervalidasi untuk mode form ini.</p>
                    @endif
                    <flux:button type="button" wire:click="$set('importFormId', null)">Batal</flux:button>
                </form>
            @endif
        @elseif ($tab === 'publication')
            @include('livewire.assessments.activities.workspace-publication')
        @else
            @include('livewire.assessments.activities.workspace-recap')
        @endif
    </section>
</div>
