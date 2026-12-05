<div class="mx-auto max-w-7xl space-y-5 px-4 py-5 sm:px-6 lg:py-8">
    @php
        $states = ['draft' => 'Draf', 'submitted' => 'Diajukan', 'returned' => 'Perlu perbaikan', 'approved' => 'Disetujui'];
        $canManage = auth()->user()->can('gudep.finance.manage');
        $canApprove = auth()->user()->can('gudep.finance.lpj.approve');
        $canExport = auth()->user()->can('reports.export');
        $editable = $report && $canManage && in_array($report->status, ['draft', 'returned'], true);
        $formatRupiah = fn ($amount) => 'Rp'.number_format((int) $amount, 0, ',', '.');
        $kinds = \App\Models\GudepFinancialReport::KINDS;
    @endphp
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ $report?->title() ?? 'LPJ Keuangan' }}</flux:heading>
            @if ($report)
                <flux:text>{{ $snapshot['gudep'] }} · {{ $report->starts_on->format('d/m/Y') }}–{{ $report->ends_on->format('d/m/Y') }} · Versi {{ $report->version }}</flux:text>
            @endif
        </div>
        <div class="flex gap-2">
            @if ($report)
                <flux:button wire:click="close">Daftar LPJ</flux:button>
            @elseif ($canManage)
                <flux:button wire:click="$toggle('creating')" variant="primary">{{ $creating ? 'Tutup formulir' : 'Buat LPJ Keuangan' }}</flux:button>
            @endif
            <flux:button :href="route('finance.index', $report?->activity_id ? ['activity' => $report->activity_id] : [])">Buku Kas</flux:button>
        </div>
    </div>

    @if (session('status'))
        <p role="status" class="rounded border border-emerald-300 p-3 text-sm text-emerald-700 dark:text-emerald-300">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <div role="alert" class="space-y-1 rounded border border-red-400 p-3 text-sm text-red-700 dark:text-red-300">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if (! $report)
        @if ($creating && $canManage)
            <form wire:submit="createReport" class="grid gap-4 rounded-xl border border-zinc-200 p-4 sm:grid-cols-3 dark:border-zinc-700">
                <flux:select wire:model.live="kind" label="Lingkup laporan">
                    @foreach ($kinds as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="gudepId" label="Gugus Depan">
                    <option value="">Pilih Gudep</option>
                    @foreach ($groups as $group)
                        <option value="{{ $group->id }}">{{ $group->name }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="yearId" label="Tahun pelajaran">
                    <option value="">Pilih tahun pelajaran</option>
                    @foreach ($years as $year)
                        <option value="{{ $year->id }}">{{ $year->name }}</option>
                    @endforeach
                </flux:select>
                @if ($kind === 'activity')
                    <flux:select wire:model.live="activityId" label="Kegiatan">
                        <option value="">Pilih kegiatan</option>
                        @foreach ($activities as $activity)
                            <option value="{{ $activity->id }}">{{ $activity->title }}</option>
                        @endforeach
                    </flux:select>
                    @if ($subactivities->isNotEmpty())
                        <flux:select wire:model.live="activityScope" label="Lingkup kegiatan">
                            <option value="self">Hanya kegiatan ini</option>
                            <option value="all">Seluruh subkegiatan</option>
                            <option value="selected">Subkegiatan terpilih</option>
                        </flux:select>
                        @if ($activityScope !== 'self')
                            <flux:checkbox wire:model="includeParentActivity" label="Sertakan transaksi langsung kegiatan induk" />
                        @endif
                        @if ($activityScope === 'selected')
                            <fieldset class="space-y-2">
                                <legend>Subkegiatan</legend>
                                @foreach ($subactivities as $child)
                                    <flux:checkbox wire:model="subactivityIds" :value="$child->id" :label="$child->title" />
                                @endforeach
                            </fieldset>
                        @endif
                    @endif
                @elseif ($kind === 'semester')
                    <flux:select wire:model="semesterId" label="Semester">
                        <option value="">Pilih semester</option>
                        @foreach ($semesters as $semester)
                            <option value="{{ $semester->id }}">{{ $semester->name }}</option>
                        @endforeach
                    </flux:select>
                @elseif ($kind === 'month' || $kind === 'custom')
                    <flux:input wire:model="from" :label="$kind === 'month' ? 'Pilih tanggal pada bulan laporan' : 'Tanggal mulai'" type="date" required />
                    @if ($kind === 'custom')
                        <flux:input wire:model="until" label="Tanggal selesai" type="date" required />
                    @endif
                @endif
                <flux:select wire:model="category" label="Kategori transaksi">
                    <option value="">Semua kategori</option>
                    @foreach ($categories as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="fundingSource" label="Sumber dana">
                    <option value="">Semua sumber dana</option>
                    @foreach ($fundingSources as $source)
                        <option value="{{ $source }}">{{ $source }}</option>
                    @endforeach
                </flux:select>
                <div class="self-end"><flux:button type="submit" variant="primary">Buat draf</flux:button></div>
            </form>
        @endif
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead><tr><th scope="col">Laporan</th><th scope="col">Gugus Depan</th><th scope="col">Periode</th><th scope="col">Versi</th><th scope="col">Status</th></tr></thead>
                <tbody>
                    @forelse ($reports as $item)
                        <tr wire:key="finance-report-{{ $item->id }}">
                            <td><button type="button" class="font-medium text-emerald-700 hover:underline dark:text-emerald-400" wire:click="open({{ $item->id }})">{{ $item->title() }}</button></td>
                            <td>{{ $item->scoutGroup->name }}</td><td>{{ $item->starts_on->format('d/m/Y') }}–{{ $item->ends_on->format('d/m/Y') }}</td><td>{{ $item->version }}</td>
                            <td>{{ $item->officialDocument ? 'Terbit' : $states[$item->status] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-6 text-center">Belum ada LPJ Keuangan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $reports->links() }}
    @else
        <dl class="grid gap-3 border-y border-zinc-200 py-4 sm:grid-cols-4 dark:border-zinc-700">
            <div><dt>Status</dt><dd>{{ $report->officialDocument ? 'Terbit' : $states[$report->status] }}</dd></div>
            <div><dt>Penerimaan</dt><dd class="text-lg font-semibold">{{ $formatRupiah($snapshot['totals']['income']) }}</dd></div>
            <div><dt>Pengeluaran</dt><dd class="text-lg font-semibold">{{ $formatRupiah($snapshot['totals']['expense']) }}</dd></div>
            <div><dt>{{ $snapshot['closing'] === null ? 'Selisih penerimaan dan pengeluaran' : 'Saldo kas akhir' }}</dt><dd class="text-lg font-semibold">{{ $formatRupiah($snapshot['closing'] ?? ($snapshot['totals']['income'] - $snapshot['totals']['expense'])) }}</dd></div>
        </dl>
        @if (!empty($snapshot['activity_sources']))
            <flux:text>Lingkup laporan · {{ implode(', ', array_column($snapshot['activity_sources'], 'title')) }}</flux:text>
        @endif
        @if ($snapshot['draft_count'] || $snapshot['warnings'] || $report->review_notes)
            <div role="status" class="space-y-1 rounded border border-amber-300 p-3 text-sm dark:border-amber-800">
                @if ($snapshot['draft_count'])
                    <p>{{ $snapshot['draft_count'] }} transaksi draf perlu diselesaikan sebelum pengajuan.</p>
                @endif
                @foreach ($snapshot['warnings'] as $warning)
                    <p>{{ $warning }}</p>
                @endforeach
                @if ($report->review_notes)
                    <p>Catatan pemeriksa — {{ $report->review_notes }}</p>
                @endif
            </div>
        @endif

        <section class="space-y-3">
            <flux:heading size="lg">Anggaran dan realisasi</flux:heading>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr><th scope="col">Kategori</th><th scope="col">Anggaran</th><th scope="col">Realisasi</th><th scope="col">Sisa anggaran</th></tr></thead>
                    <tbody>
                        @forelse ($snapshot['comparison'] as $row)
                            <tr><td>{{ $row['label'] }}</td><td>{{ $row['budget'] === null ? 'Belum dialokasikan' : $formatRupiah($row['budget']) }}</td><td>{{ $formatRupiah($row['expense']) }}</td><td>{{ $row['budget'] === null ? '—' : $formatRupiah($row['budget'] - $row['expense']) }}</td></tr>
                        @empty
                            <tr><td colspan="4">Belum ada rincian pada lingkup laporan ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        <section class="space-y-3">
            <flux:heading size="lg">Transaksi posted</flux:heading>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr><th scope="col">Tanggal</th><th scope="col">Uraian</th><th scope="col">Jenis</th><th scope="col">Nominal</th><th scope="col">Bukti privat</th></tr></thead>
                    <tbody>
                        @forelse (array_slice($snapshot['rows'], 0, 100) as $row)
                            <tr wire:key="finance-entry-{{ $row['id'] }}">
                                <td>{{ $row['date'] }}</td><td>{{ $row['description'] }}@if ($row['funding_source'])<span class="block text-xs">{{ $row['funding_source'] }}</span>@endif</td><td>{{ $row['direction'] === 'income' ? 'Penerimaan' : 'Pengeluaran' }}{{ $row['reversal_of_id'] ? ' · Pembalikan' : '' }}</td><td>{{ $formatRupiah($row['amount']) }}</td>
                                <td>
                                    @forelse ($row['evidence'] as $evidence)
                                        <a class="block text-emerald-700 hover:underline dark:text-emerald-400" href="{{ route('administration.finance.evidence.download', $evidence['id']) }}">{{ $evidence['original_filename'] }}</a>
                                    @empty
                                        —
                                    @endforelse
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">Belum ada transaksi posted dalam lingkup laporan.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if (count($snapshot['rows']) > 100)
                <flux:text>100 dari {{ count($snapshot['rows']) }} transaksi. Ekspor laporan lengkap untuk melihat seluruh baris.</flux:text>
            @endif
        </section>

        <section class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
            <flux:heading size="lg">Pertanggungjawaban dan pengesahan</flux:heading>
            @if ($editable)
                <flux:textarea wire:model="notes" rows="3" label="Catatan pertanggungjawaban" />
                <div class="flex flex-wrap gap-2">
                    <flux:button wire:click="saveNotes">Simpan catatan</flux:button>
                    <flux:button variant="primary" wire:click="changeStatus('submit')" wire:confirm="Ajukan data dan catatan LPJ Keuangan?">Ajukan</flux:button>
                </div>
            @elseif ($report->notes)
                <p class="whitespace-pre-line text-sm">{{ $report->notes }}</p>
            @endif
            @if ($report->status === 'submitted' && $canApprove)
                <flux:textarea wire:model="reason" rows="2" label="Catatan bila dikembalikan" />
                <div class="flex flex-wrap gap-2">
                    <flux:button variant="primary" wire:click="changeStatus('approve')" wire:confirm="Sahkan snapshot LPJ Keuangan ini?">Sahkan</flux:button>
                    <flux:button wire:click="changeStatus('return')">Kembalikan</flux:button>
                </div>
            @elseif ($report->status === 'approved')
                <flux:text>Disahkan oleh {{ $snapshot['approver'] }} pada {{ $report->approved_at->timezone('Asia/Makassar')->format('d/m/Y H:i') }} WITA.</flux:text>
                @if ($canManage && $revisions->first()->id === $report->id)
                    <flux:textarea wire:model="reason" rows="2" label="Alasan revisi" />
                    <flux:button wire:click="changeStatus('revise')">Buat revisi</flux:button>
                @endif
            @endif
            @if ($canExport)
                <div class="flex flex-wrap items-end gap-2">
                    <flux:select wire:model="format" label="Format pratinjau">
                        <option value="summary">Ringkas</option>
                        <option value="complete">Lengkap tanpa daftar bukti</option>
                        <option value="evidence">Lengkap dengan bukti transaksi</option>
                    </flux:select>
                    <flux:button data-file-preview wire:click="exportPreview">Pratinjau PDF</flux:button>
                    <flux:button data-file-preview wire:click="exportExcel">Ekspor Excel</flux:button>
                    @if ($report->officialDocument)
                        <flux:button :href="route('reports.published-documents.show', ['code' => $report->officialDocument->code])">Buka arsip</flux:button>
                    @elseif ($report->status === 'approved')
                        <flux:button wire:click="publish" wire:confirm="Terbitkan LPJ Keuangan resmi?">Terbitkan</flux:button>
                    @endif
                </div>
            @endif
        </section>
        @if ($revisions->count() > 1)
            <section class="space-y-2">
                <flux:heading size="lg">Riwayat LPJ</flux:heading>
                @foreach ($revisions as $version)
                    <div wire:key="finance-version-{{ $version->id }}" class="flex flex-wrap items-center gap-3 border-b border-zinc-200 pb-2 text-sm dark:border-zinc-700">
                        <flux:button size="sm" wire:click="open({{ $version->id }})">Versi {{ $version->version }}</flux:button>
                        <span>{{ $states[$version->status] }}</span>
                        <span>{{ $version->revision_reason }}</span>
                    </div>
                @endforeach
            </section>
        @endif
    @endif
</div>
