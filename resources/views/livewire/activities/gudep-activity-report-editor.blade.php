<div class="mx-auto max-w-7xl space-y-5 px-4 py-5 sm:px-6 lg:py-8"
    x-data="autosave" x-on:input="edit($event.target)" x-on:autosave:flush="flush()">
    @php
        $canEdit = auth()->user()->can('activities.update');
        $canApprove = auth()->user()->can('gudep.activity_lpj.approve');
        $canExport = auth()->user()->can('reports.export');
        $canSeeFinance = auth()->user()->can('gudep.finance.view');
        $editable = $report && $canEdit && in_array($report->status, ['draft', 'returned'], true);
        $sourceData = $report?->snapshot['data'] ?? $report?->source_data ?? [];
        if ($editable) {
            $sourceData = $report->source_data;
        }
        $states = ['draft' => 'Draf', 'submitted' => 'Diajukan', 'returned' => 'Perlu perbaikan', 'approved' => 'Disahkan'];
        $sectionsStates = ['empty' => 'Belum diisi', 'filled' => 'Terisi', 'review' => 'Perlu diperiksa', 'complete' => 'Lengkap', 'not_applicable' => 'Tidak berlaku'];
        $templates = \App\Services\GudepActivityReportService::TEMPLATES;
        $roles = \App\Services\GudepActivityReportService::ROLES;
    @endphp
    @if ($editable)
        <div data-autosave-scope="{{ \App\Support\AutosaveChanges::scope('activity-lpj', $report->id) }}">
            <x-autosave-status />
        </div>
    @endif
    <header class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:text>LPJ Kegiatan Khusus</flux:text>
            <flux:heading size="xl" level="1">{{ $sourceData['identity']['title'] ?? $activity->title }}</flux:heading>
            @if ($report)
                <flux:text>{{ $sourceData['identity']['gudep'] ?? $report->scoutGroup->name }} · {{ $report->template_name ?? $templates[$report->template] }} · Versi {{ $report->version }}</flux:text>
            @endif
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($report)<flux:button x-on:click="afterSave('close')">Daftar versi</flux:button>@endif
            <flux:button :href="route('activities.index')" wire:navigate>Kegiatan</flux:button>
        </div>
    </header>
    @if (session('status'))
        <p role="status" class="rounded border border-emerald-300 p-3 text-sm text-emerald-700 dark:text-emerald-300">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <div role="alert" class="space-y-1 rounded border border-red-400 p-3 text-sm text-red-700 dark:text-red-300">
            @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    @if (! $report)
        @if ($canEdit)
            <form wire:submit="createReport" class="grid gap-3 rounded-lg border border-zinc-200 p-4 sm:grid-cols-3 dark:border-zinc-700">
                <flux:select wire:model="gudepId" label="Gugus Depan">
                    <option value="">Pilih Gudep</option>
                    @foreach ($groups as $group)<option value="{{ $group->id }}">{{ $group->name }}</option>@endforeach
                </flux:select>
                <flux:select wire:model.live="role" label="Peran Gudep">
                    @foreach ($roles as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </flux:select>
                <flux:select wire:model="template" label="Template" :disabled="$role === 'delegate'">
                    @foreach ($templates as $value => $label)<option value="{{ $value }}" @selected($role === 'delegate' && $value === 'delegation')>{{ $label }}</option>@endforeach
                    @foreach ($localTemplates->where('is_active', true) as $localTemplate)
                        <option value="school:{{ $localTemplate->id }}">{{ $localTemplate->name }} · Sekolah</option>
                    @endforeach
                </flux:select>
                <div><flux:button type="submit" variant="primary">Mulai atau buka LPJ Gudep</flux:button></div>
            </form>
        @endif
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr><th scope="col">Gugus Depan</th><th scope="col">Template</th><th scope="col">Versi</th><th scope="col">Status</th><th scope="col">Alasan revisi</th></tr></thead>
                <tbody>
                    @forelse ($reports as $item)
                        <tr wire:key="lpj-version-{{ $item->id }}">
                            <td><button type="button" class="font-medium text-emerald-700 hover:underline dark:text-emerald-400" wire:click="open({{ $item->id }})">{{ $item->scoutGroup->name }}</button></td>
                            <td>{{ $item->template_name ?? $templates[$item->template] }}</td><td>{{ $item->version }}</td><td>{{ $item->report_verification_id ? 'Terbit' : $states[$item->status] }}</td><td>{{ $item->revision_reason ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Belum ada LPJ Kegiatan Khusus.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @can('gudep.activity_lpj.templates.manage')
            @if ($localTemplates->isNotEmpty())
                <section class="space-y-2">
                    <flux:heading>Template sekolah</flux:heading>
                    @foreach ($localTemplates as $localTemplate)
                        <div wire:key="local-template-{{ $localTemplate->id }}" class="flex justify-between gap-2 border-b border-zinc-200 py-2 dark:border-zinc-700">
                            <span>{{ $localTemplate->name }}</span>
                            <flux:button size="sm" wire:click="toggleTemplate({{ $localTemplate->id }})">{{ $localTemplate->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</flux:button>
                        </div>
                    @endforeach
                </section>
            @endif
        @endcan
    @else
        @php
            $required = collect($report->sections)->where('required', true);
            $completed = $required->where('status', 'complete')->count();
        @endphp
        <div class="space-y-2 border-y border-zinc-200 py-4 dark:border-zinc-700">
            <div class="flex justify-between gap-2">
                <label for="special-lpj-progress" class="text-sm">Bagian wajib lengkap {{ $completed }}/{{ $required->count() }}</label>
                <flux:badge>{{ $report->officialDocument ? 'Terbit' : $states[$report->status] }}</flux:badge>
            </div>
            <progress id="special-lpj-progress" max="{{ $required->count() }}" value="{{ $completed }}" class="h-2 w-full accent-emerald-600"></progress>
        </div>
        @if ($report->review_notes)
            <flux:callout variant="warning" heading="Catatan pemeriksa">{{ $report->review_notes }}</flux:callout>
        @endif
        <div class="grid gap-4 lg:grid-cols-[17rem_1fr]">
            <nav aria-label="Bagian LPJ" class="space-y-1">
                @foreach ($report->sections as $index => $item)
                    <button type="button" wire:key="lpj-section-{{ $index }}" x-on:click="afterSave('selectSection', {{ $index }})" @if ($sectionIndex === $index) aria-current="true" @endif
                        @class(['flex w-full justify-between gap-2 rounded-md px-3 py-2 text-left text-sm hover:bg-zinc-100 dark:hover:bg-zinc-800',
                            'bg-zinc-100 font-semibold dark:bg-zinc-800' => $sectionIndex === $index])>
                        <span>{{ $item['title'] }}</span>
                        <span @class(['shrink-0 text-xs', 'text-emerald-700 dark:text-emerald-400' => $item['status'] === 'complete'])>{{ $sectionsStates[$item['status']] }}</span>
                    </button>
                @endforeach
                @if ($editable)
                    <form x-on:submit.prevent="afterSave('addSection')" class="space-y-2 pt-4">
                        <flux:input wire:model="customTitle" label="Judul bagian tambahan" />
                        <flux:checkbox wire:model="customRequired" label="Bagian wajib" />
                        <flux:button type="submit" size="sm">Tambah bagian</flux:button>
                    </form>
                @endif
            </nav>
            <section wire:key="lpj-editor-{{ $report->id }}-{{ $sectionIndex }}" class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading size="lg">{{ $section['title'] }}</flux:heading>
                @if ($section['source'] && ! in_array($section['source'], ['approval', 'finance'], true))
                    @if ($report->synced_at)
                        <flux:text>Data kegiatan diperbarui {{ $report->synced_at->timezone('Asia/Makassar')->format('d/m/Y H:i') }} WITA.</flux:text>
                    @endif
                    @include('reports.pdf.administration.partials.gudep-activity-source', ['source' => $section['source'], 'data' => $sourceData, 'compactView' => true])
                @endif
                @if ($section['source'] === 'finance')
                    @if ($editable)
                        <form wire:submit="saveFinance" class="space-y-3">
                            @if ($canSeeFinance)
                                <flux:select wire:model="financialReportId" label="LPJ Keuangan yang disahkan">
                                    <option value="">Pilih laporan bila relevan</option>
                                    @foreach ($financialReports as $financialReport)
                                        <option value="{{ $financialReport->id }}">{{ $financialReport->title() }} · Versi {{ $financialReport->version }}</option>
                                    @endforeach
                                </flux:select>
                                <flux:button size="sm" :href="route('finance.lpj', ['activity' => $activity->id])" variant="ghost">Buka LPJ Keuangan</flux:button>
                            @endif
                            <flux:textarea wire:model="financeException" label="Alasan pengecualian bila ada transaksi tanpa LPJ Keuangan" rows="2" />
                            <flux:button type="submit" size="sm">Simpan referensi keuangan</flux:button>
                        </form>
                    @else
                        @include('reports.pdf.administration.partials.gudep-activity-source', ['source' => 'finance', 'data' => $sourceData, 'finance' => $report->snapshot['finance'] ?? null, 'compactView' => true])
                    @endif
                @endif
                @if ($editable)
                    <form x-on:submit.prevent="afterSave('saveSection')" class="space-y-3">
                        <x-rich-text-editor wire:key="lpj-narrative-{{ $report->id }}-{{ $sectionIndex }}" wire:model="narrative"
                            :autosave-record="$sectionIndex" autosave-field="narrative" label="Narasi bagian" />
                        <flux:select wire:model="sectionStatus" label="Status bagian">
                            @foreach ($sectionsStates as $value => $label)
                                @if ($value !== 'not_applicable' || ! $section['required'])<option value="{{ $value }}">{{ $label }}</option>@endif
                            @endforeach
                        </flux:select>
                        <flux:button type="submit" variant="primary">Simpan bagian</flux:button>
                    </form>
                @elseif ($section['narrative'])
                    <div class="text-sm">{!! \App\Services\RichText::html($section['narrative']) !!}</div>
                @endif
                <div class="flex justify-between gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    <flux:button size="sm" x-on:click="afterSave('selectSection', {{ $sectionIndex - 1 }})" :disabled="$sectionIndex <= 0">Sebelumnya</flux:button>
                    <flux:button size="sm" x-on:click="afterSave('selectSection', {{ $sectionIndex + 1 }})" :disabled="$sectionIndex >= count($report->sections) - 1">Selanjutnya</flux:button>
                </div>
            </section>
        </div>
        <section class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
            <flux:heading size="lg">Pengesahan dan dokumen</flux:heading>
            @if ($editable)
                @if ($subactivities->isNotEmpty())
                    <flux:select wire:model.live="activityScope" label="Lingkup sinkronisasi">
                        <option value="self">Hanya kegiatan ini</option>
                        <option value="all">Kegiatan ini dan seluruh subkegiatan</option>
                        <option value="selected">Kegiatan ini dan subkegiatan terpilih</option>
                    </flux:select>
                    @if ($activityScope === 'selected')
                        <fieldset class="space-y-2">
                            <legend>Subkegiatan</legend>
                            @foreach ($subactivities as $child)
                                <flux:checkbox wire:model="subactivityIds" :value="$child->id" :label="$child->title" />
                            @endforeach
                        </fieldset>
                    @endif
                @endif
                <div class="flex flex-wrap gap-2">
                    <flux:button x-on:click="afterSave('syncSources')">Perbarui data sumber</flux:button>
                    <flux:button variant="primary" x-on:click="if (confirm('Ajukan bagian LPJ yang sudah disimpan?')) afterSave('changeStatus', 'submit')">Ajukan LPJ</flux:button>
                </div>
            @elseif ($report->status === 'submitted' && $canApprove)
                <flux:textarea wire:model="reason" label="Catatan bila dikembalikan" rows="2" />
                <div class="flex gap-2">
                    <flux:button variant="primary" wire:click="changeStatus('approve')" wire:confirm="Sahkan LPJ Kegiatan Khusus ini?">Sahkan</flux:button>
                    <flux:button wire:click="changeStatus('return')">Kembalikan</flux:button>
                </div>
            @elseif ($report->status === 'approved')
                <flux:text>Disahkan oleh {{ $report->snapshot['approver'] }} pada {{ $report->approved_at->timezone('Asia/Makassar')->format('d/m/Y H:i') }} WITA.</flux:text>
                @if ($canEdit && $reports->firstWhere('scout_group_id', $report->scout_group_id)->id === $report->id)
                    <flux:textarea wire:model="reason" label="Alasan revisi" rows="2" />
                    <flux:button wire:click="changeStatus('revise')">Buat revisi</flux:button>
                @endif
            @endif
            @if ($canExport)
                <div class="flex flex-wrap items-end gap-2">
                    <flux:select wire:model="format" label="Format pratinjau">
                        <option value="summary">Ringkas</option><option value="complete">Lengkap</option><option value="attachments">Lengkap dengan daftar lampiran</option>
                    </flux:select>
                    <flux:button data-file-preview wire:click="exportPreview">Pratinjau PDF</flux:button>
                    @if ($report->officialDocument)
                        <flux:button :href="route('reports.published-documents.show', ['code' => $report->officialDocument->code])">Buka arsip</flux:button>
                    @elseif ($report->status === 'approved')
                        <flux:button wire:click="publish" wire:confirm="Terbitkan LPJ Kegiatan Khusus resmi?">Terbitkan</flux:button>
                    @endif
                </div>
            @endif
        </section>
        @can('gudep.activity_lpj.templates.manage')
            <form wire:submit="saveTemplate" class="flex flex-wrap items-end gap-2">
                <flux:input wire:model="templateName" label="Nama template sekolah" placeholder="Nama yang sama memperbarui susunan" />
                <flux:button type="submit">Simpan susunan sebagai template</flux:button>
            </form>
        @endcan
    @endif
</div>
