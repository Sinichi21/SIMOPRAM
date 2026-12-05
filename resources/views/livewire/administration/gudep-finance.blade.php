<div class="mx-auto max-w-7xl space-y-6 px-4 py-5 sm:px-6 lg:py-8"
    x-data="autosave" x-on:input="edit($event.target)"
    x-on:focusout="if ($event.target.matches('[data-autosave-field]')) flush()">
    {{-- Heading --}}
    <header class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="space-y-1">
            <p class="text-xs font-semibold uppercase tracking-widest text-emerald-700 dark:text-emerald-400">Modul Keuangan</p>
            <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50 sm:text-3xl">{{ $activityContext ? 'Keuangan '.$activityContext->title : 'Dashboard & Buku Kas Gudep' }}</h1>
            <p class="max-w-2xl text-sm leading-relaxed text-zinc-500 dark:text-zinc-400">
                Kelola anggaran dan buku kas Gudep. Aset, stok, dan peminjaman tetap bersumber dari Inventaris SIMPRAM.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
        <flux:button :href="route('finance.rkag')" wire:navigate>RKAG</flux:button>
        <flux:button :href="route('finance.lpj', array_filter(['activity' => $activityContext?->id, 'gudep' => $gudep?->id]))" wire:navigate>LPJ Keuangan</flux:button>
        <a href="{{ route('modules.show', 'keuangan') }}" wire:navigate
            class="inline-flex shrink-0 items-center justify-center rounded-lg border border-zinc-300 bg-white px-4 py-2.5 text-sm font-medium text-zinc-700 shadow-sm transition hover:bg-zinc-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
            Kembali ke Modul Keuangan
        </a>
        </div>
    </header>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">
            {{ session('status') }}
        </div>
    @endif

    {{-- Context filters --}}
    <section aria-label="Lingkup data" class="rounded-2xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-800 dark:bg-zinc-900 sm:p-5">
        <div class="mb-4 flex items-center justify-between gap-3">
            <div>
                <h2 class="font-semibold text-zinc-900 dark:text-zinc-100">Lingkup administrasi</h2>
                <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">Data kas dan anggaran mengikuti Gudep serta tahun ajaran yang dipilih.</p>
            </div>
            <span class="hidden rounded-full bg-zinc-100 px-3 py-1 text-xs text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300 sm:inline-flex">Data per Gudep</span>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <div>
                <label for="finance-scout-group" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-200">Gugusdepan</label>
                <select id="finance-scout-group" wire:model.live="scoutGroupId"
                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-emerald-600 focus:ring-emerald-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100">
                    <option value="">Pilih Gudep</option>
                    @foreach ($gudepOptions as $option)
                        <option value="{{ $option->id }}">{{ $option->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="finance-academic-year" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-200">Tahun ajaran</label>
                <select id="finance-academic-year" wire:model.live="academicYearId" @disabled($activityContext)
                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-emerald-600 focus:ring-emerald-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100">
                    <option value="">Pilih tahun ajaran</option>
                    @foreach ($years as $option)
                        <option value="{{ $option->id }}">{{ $option->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </section>

    @if ($activityFinance)
        <section aria-label="Ringkasan keuangan kegiatan" class="space-y-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            @if ($financeChildren->isNotEmpty())
                <flux:select wire:model.live="activityFinanceScope" label="Lingkup realisasi">
                    <option value="self">Hanya kegiatan ini</option>
                    <option value="all">Kegiatan ini dan seluruh subkegiatan</option>
                    @foreach ($financeChildren as $child)
                        <option value="{{ $child->id }}">Kegiatan ini dan {{ $child->title }}</option>
                    @endforeach
                </flux:select>
            @endif
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="lg">Keuangan kegiatan</flux:heading>
                <flux:button :href="route('finance.index').'#buku-kas'" wire:navigate>Lihat seluruh buku kas</flux:button>
            </div>
            <dl class="grid gap-3 sm:grid-cols-3">
                <div><dt>Dana diterima</dt><dd class="text-lg font-semibold tabular-nums">Rp{{ number_format($activityFinance['income'], 0, ',', '.') }}</dd></div>
                <div><dt>Realisasi pengeluaran</dt><dd class="text-lg font-semibold tabular-nums">Rp{{ number_format($activityFinance['expense'], 0, ',', '.') }}</dd></div>
                <div><dt>Penerimaan dikurangi pengeluaran</dt><dd class="text-lg font-semibold tabular-nums">Rp{{ number_format($activityFinance['income'] - $activityFinance['expense'], 0, ',', '.') }}</dd></div>
            </dl>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr><th scope="col">RKAG</th><th scope="col">Tahun anggaran</th><th scope="col">Anggaran</th><th scope="col">Realisasi</th><th scope="col">Sisa anggaran</th><th scope="col">Penyerapan</th></tr></thead>
                    <tbody>
                        @forelse ($activityFinance['plans'] as $plan)
                            <tr>
                                <td>{{ $plan['title'] }}</td><td>{{ $plan['year'] }}</td>
                                <td>Rp{{ number_format($plan['budget'], 0, ',', '.') }}</td><td>Rp{{ number_format($plan['expense'], 0, ',', '.') }}</td>
                                <td>Rp{{ number_format($plan['budget'] - $plan['expense'], 0, ',', '.') }}</td>
                                <td>
                                    {{ number_format(100 * $plan['expense'] / $plan['budget'], 2, ',', '.') }}%
                                    @if ($plan['expense'] > $plan['budget'])
                                        <flux:badge size="sm" color="red">Melebihi anggaran</flux:badge>
                                    @elseif ($plan['warning'] && 100 * $plan['expense'] >= $plan['warning'] * $plan['budget'])
                                        <flux:badge size="sm" color="amber">Ambang peringatan</flux:badge>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6">Belum ada alokasi RKAG yang disetujui untuk kegiatan ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($gudep && $year)
        {{-- Financial overview --}}
        <section aria-label="Ringkasan buku kas" class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-2xl border border-emerald-200 bg-emerald-50/70 p-5 dark:border-emerald-900 dark:bg-emerald-950/30">
                <p class="text-sm font-medium text-emerald-800 dark:text-emerald-300">Total penerimaan</p>
                <p class="mt-2 break-words text-2xl font-bold tabular-nums tracking-tight text-emerald-950 dark:text-emerald-100">Rp {{ number_format($income, 0, ',', '.') }}</p>
                <p class="mt-2 text-xs text-emerald-700 dark:text-emerald-400">Transaksi yang sudah diposting</p>
            </div>
            <div class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-600 dark:text-zinc-300">Total pengeluaran</p>
                <p class="mt-2 break-words text-2xl font-bold tabular-nums tracking-tight text-zinc-900 dark:text-zinc-100">Rp {{ number_format($expense, 0, ',', '.') }}</p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Transaksi yang sudah diposting</p>
            </div>
            <div class="rounded-2xl border border-zinc-200 bg-zinc-900 p-5 text-white dark:border-zinc-700 dark:bg-zinc-800">
                <p class="text-sm font-medium text-zinc-300">Saldo berjalan</p>
                <p class="mt-2 break-words text-2xl font-bold tabular-nums tracking-tight text-white">Rp {{ number_format($openingBalance + $income - $expense, 0, ',', '.') }}</p>
                <p class="mt-2 text-xs text-zinc-300">Termasuk saldo awal; belum direkonsiliasi dengan kas fisik</p>
            </div>
        </section>

        {{-- The dashboard uses all posted, reversal-adjusted expenditure, including uncategorized budgets. --}}
        @php
            $totalBudget = (int) $budgets->sum('allocated_amount');
            $totalRealization = (int) $expense;
            $budgetRemaining = $totalBudget - $totalRealization;
            $absorption = $totalBudget > 0 ? round(($totalRealization / $totalBudget) * 100, 1) : null;
        @endphp
        <section aria-labelledby="finance-budget-overview" class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 id="finance-budget-overview" class="text-lg font-semibold text-zinc-900 dark:text-zinc-100">Ringkasan anggaran dan realisasi</h2>
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Periode {{ $year->name }} · {{ $gudep->name }} · hanya pengeluaran posted (setelah pembalikan).</p>
                </div>
                @if ($totalBudget <= 0)
                    <span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-medium text-amber-800 dark:bg-amber-950 dark:text-amber-300">Anggaran belum ditetapkan</span>
                @elseif ($budgetRemaining < 0)
                    <span class="rounded-full bg-red-50 px-3 py-1 text-xs font-medium text-red-700 dark:bg-red-950 dark:text-red-300">Melebihi anggaran</span>
                @else
                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">Dalam anggaran</span>
                @endif
            </div>
            <div class="mt-4 grid gap-3 sm:grid-cols-3">
                <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/50">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">Total alokasi</p>
                    <p class="mt-1 text-xl font-semibold tabular-nums">Rp {{ number_format($totalBudget, 0, ',', '.') }}</p>
                </div>
                <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/50">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">Realisasi pengeluaran</p>
                    <p class="mt-1 text-xl font-semibold tabular-nums">Rp {{ number_format($totalRealization, 0, ',', '.') }}</p>
                </div>
                <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/50">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">Selisih anggaran</p>
                    <p class="mt-1 text-xl font-semibold tabular-nums {{ $budgetRemaining < 0 ? 'text-red-600 dark:text-red-400' : '' }}">Rp {{ number_format($budgetRemaining, 0, ',', '.') }}</p>
                </div>
            </div>
            <div class="mt-4">
                <div class="mb-1 flex items-center justify-between gap-2 text-xs text-zinc-600 dark:text-zinc-300">
                    <span>Serapan anggaran</span>
                    <span class="font-semibold tabular-nums">{{ $absorption === null ? 'Belum tersedia' : number_format($absorption, 1, ',', '.').'%' }}</span>
                </div>
                <div role="progressbar" aria-label="Serapan anggaran" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $absorption === null ? 0 : min(100, max(0, $absorption)) }}" class="h-2.5 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700">
                    <div class="h-full rounded-full {{ $budgetRemaining < 0 ? 'bg-red-600' : 'bg-emerald-600' }}" style="width: {{ $absorption === null ? 0 : min(100, max(0, $absorption)) }}%"></div>
                </div>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                    @if ($totalBudget <= 0)
                        Serapan belum dapat dihitung karena belum ada alokasi anggaran. Pengeluaran tetap ditampilkan agar tidak tersembunyi.
                    @else
                        Serapan dapat melebihi 100%; batang indikator dibatasi secara visual pada 100%.
                    @endif
                </p>
            </div>
        </section>

        @if ($cashPeriod?->status === 'closed')
            @can('reports.export')
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 dark:border-emerald-900 dark:bg-emerald-950/30">
                    <div>
                        <p class="text-sm font-semibold text-emerald-900 dark:text-emerald-200">LPJ Keuangan siap diterbitkan</p>
                        <p class="text-xs text-emerald-700 dark:text-emerald-400">Periode telah ditutup dan disetujui oleh petugas berbeda.</p>
                    </div>
                    <button type="button" wire:click="publishFinanceLpj" wire:loading.attr="disabled" wire:target="publishFinanceLpj"
                        class="rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:opacity-50">
                        Terbitkan LPJ Keuangan PDF
                    </button>
                </div>
            @endcan
        @endif

        {{-- Annual financial period --}}
        <section aria-labelledby="finance-period-heading" class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">Pengendalian periode</p>
                    <h2 id="finance-period-heading" class="mt-1 text-lg font-semibold">Saldo awal & tutup buku</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Saldo awal ditetapkan sebelum transaksi pertama diposting. Tutup buku mengunci tahun ajaran ini.</p>
                </div>
                @if ($cashPeriod?->status === 'closed')
                    <span class="rounded-full bg-zinc-100 px-3 py-1 text-xs font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">Periode ditutup</span>
                @elseif ($cashPeriod?->close_requested_at !== null)
                    <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800 dark:bg-amber-950 dark:text-amber-300">Menunggu persetujuan</span>
                @elseif (! $cashPeriod?->opening_set_at)
                    <span class="rounded-full bg-sky-50 px-3 py-1 text-xs font-semibold text-sky-700 dark:bg-sky-950 dark:text-sky-300">Saldo awal belum ditetapkan</span>
                @else
                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">Periode terbuka</span>
                @endif
            </div>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/50">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">Saldo awal</p>
                    <p class="mt-1 text-xl font-semibold tabular-nums">Rp {{ number_format($openingBalance, 0, ',', '.') }}</p>
                    <p class="mt-1 text-xs text-zinc-500">{{ $cashPeriod?->opening_set_at ? 'Ditetapkan '.$cashPeriod->opening_set_at->format('d/m/Y H:i') : 'Belum ditetapkan (diasumsikan nol)' }}</p>
                </div>
                <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/50">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $cashPeriod?->status === 'closed' ? 'Saldo akhir terkunci' : 'Saldo berjalan termasuk saldo awal' }}</p>
                    <p class="mt-1 text-xl font-semibold tabular-nums">Rp {{ number_format($openingBalance + $income - $expense, 0, ',', '.') }}</p>
                    @if ($cashPeriod?->closed_at)
                        <p class="mt-1 text-xs text-zinc-500">Ditutup {{ $cashPeriod->closed_at->format('d/m/Y H:i') }}</p>
                    @endif
                </div>
            </div>
            @if ($cashPeriod?->status === 'closed')
                <p class="mt-3 break-all text-xs text-zinc-500 dark:text-zinc-400">Checksum penutupan: {{ $cashPeriod->closing_checksum }}</p>
            @elseif (auth()->user()?->can('gudep.manage') || auth()->user()?->can('gudep.finance.manage'))
                @if (! $cashPeriod?->opening_set_at)
                    <form wire:submit="saveOpeningBalance" class="mt-4 flex flex-wrap items-end gap-3">
                        <div>
                            <label for="finance-opening-balance" class="mb-1 block text-sm font-medium">Tetapkan saldo awal (Rp)</label>
                            <input id="finance-opening-balance" type="number" min="0" step="1" wire:model="openingBalanceInput"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800" required>
                            @error('openingBalanceInput') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <button type="submit" wire:confirm="Tetapkan saldo awal? Nilai ini tidak dapat diubah setelah tersimpan." class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white">Tetapkan saldo awal</button>
                    </form>
                @endif
                @if ($cashPeriod?->opening_set_at)
                    <div class="mt-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                        <h3 class="text-sm font-semibold">Rekonsiliasi kas fisik</h3>
                        <p class="mt-1 text-xs text-zinc-500">Bandingkan uang yang dihitung dengan saldo buku. Selisih harus nol, dan transaksi tidak boleh berubah setelah pemeriksaan untuk bisa tutup buku.</p>
                        @if ($latestReconciliation)
                            <div class="mt-3 grid gap-2 text-sm sm:grid-cols-3">
                                <div>Saldo buku: <strong>Rp {{ number_format($latestReconciliation->book_balance, 0, ',', '.') }}</strong></div>
                                <div>Kas fisik: <strong>Rp {{ number_format($latestReconciliation->counted_cash, 0, ',', '.') }}</strong></div>
                                <div>Selisih: <strong class="{{ $latestReconciliation->difference === 0 ? 'text-emerald-700' : 'text-red-600' }}">Rp {{ number_format($latestReconciliation->difference, 0, ',', '.') }}</strong></div>
                            </div>
                        @endif
                        @if ($cashPeriod?->close_requested_at === null)
                        <form wire:submit="reconcileCash" class="mt-3 grid gap-3 md:grid-cols-2">
                            <div>
                                <label for="cash-counted-balance" class="mb-1 block text-sm font-medium">Jumlah kas fisik (Rp)</label>
                                <input id="cash-counted-balance" type="number" min="0" step="1" wire:model="countedCashInput" required
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                                @error('countedCashInput') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="cash-reconciliation-notes" class="mb-1 block text-sm font-medium">Catatan pemeriksaan</label>
                                <textarea id="cash-reconciliation-notes" wire:model="reconciliationNotesInput" rows="2" required maxlength="3000"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800"></textarea>
                                @error('reconciliationNotesInput') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="md:col-span-2">
                                <button type="submit" wire:loading.attr="disabled" wire:target="reconcileCash"
                                    class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Catat rekonsiliasi</button>
                            </div>
                        </form>
                        @endif
                    </div>
                @if ($cashPeriod?->close_requested_at)
                    <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
                        <p class="font-semibold">Menunggu persetujuan penutupan</p>
                        <p class="mt-1">Diajukan {{ $cashPeriod->close_requested_at->format('d/m/Y H:i') }}. Saldo yang diajukan: Rp {{ number_format($cashPeriod->close_requested_balance, 0, ',', '.') }}.</p>
                        <p class="mt-1">Transaksi dan perubahan anggaran dibekukan sampai keputusan diberikan.</p>
                        @if (auth()->user()?->can('gudep.finance.close.approve') && (int) $cashPeriod->close_requested_by !== (int) auth()->id())
                            <div class="mt-3 flex flex-wrap gap-2">
                                <button type="button" wire:click="approveCashPeriodClosure" wire:confirm="Setujui dan kunci buku kas tahun ajaran ini secara permanen?" class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-semibold text-white">Setujui tutup buku</button>
                            </div>
                            <form wire:submit="rejectCashPeriodClosure" class="mt-3 space-y-2 rounded-lg border border-amber-300 p-3 dark:border-amber-800">
                                <label for="cash-close-rejection-reason" class="block text-xs font-semibold">Alasan penolakan (wajib, minimal 10 karakter)</label>
                                <textarea id="cash-close-rejection-reason" wire:model="closeRejectionReason" rows="2" maxlength="3000" required
                                    class="w-full rounded-lg border border-amber-300 bg-white p-2.5 text-sm text-zinc-900 dark:border-amber-800 dark:bg-zinc-900 dark:text-zinc-100"
                                    placeholder="Jelaskan data atau bukti yang harus diperbaiki sebelum mengajukan ulang..."></textarea>
                                @error('closeRejectionReason') <p class="text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                                <button type="submit" wire:loading.attr="disabled" wire:target="rejectCashPeriodClosure"
                                    wire:confirm="Tolak permohonan dengan alasan ini dan buka kembali pengelolaan kas?"
                                    class="rounded-lg border border-amber-700 px-4 py-2 text-xs font-semibold hover:bg-amber-100 disabled:opacity-50 dark:hover:bg-amber-950">
                                    Tolak dengan alasan
                                </button>
                            </form>
                        @endif
                    </div>
                @elseif ($cashPeriod?->opening_set_at)
                    <details class="mt-4 rounded-xl border border-amber-200 p-4 dark:border-amber-900">
                        <summary class="flex cursor-pointer items-center gap-2 text-sm font-semibold text-amber-800 dark:text-amber-300">
                            <span>Ajukan tutup buku tahun ajaran</span>
                            <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs dark:bg-amber-900">Perlu persetujuan 2 petugas</span>
                        </summary>
                        <form wire:submit="closeCashPeriod" class="mt-3 space-y-3">
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Seluruh draf harus diselesaikan dan rekonsiliasi terakhir harus cocok dengan saldo buku. Setelah ditutup, anggaran, transaksi, pembalikan dan lampiran bukti tidak bisa diubah.</p>
                            <label for="finance-close-notes" class="block text-sm font-medium">Catatan penutupan (min. 10 karakter)</label>
                            <textarea id="finance-close-notes" wire:model="closingNotesInput" rows="2" maxlength="3000" required class="w-full rounded-lg border border-zinc-300 bg-white p-3 text-sm dark:border-zinc-700 dark:bg-zinc-800"></textarea>
                            @error('closingNotesInput') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            <button type="submit" wire:confirm="Ajukan penutupan untuk diperiksa dan disetujui petugas berbeda?" class="rounded-lg bg-amber-800 px-4 py-2 text-sm font-semibold text-white">Ajukan penutupan</button>
                        </form>
                    </details>
                @endif
                @endif
            @endif
        </section>

        @if ($closeDecisions->isNotEmpty())
            <section aria-labelledby="cash-decision-history-heading" class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                <h2 id="cash-decision-history-heading" class="text-base font-semibold">Riwayat permohonan & keputusan tutup buku</h2>
                <p class="mt-1 text-xs text-zinc-500">Riwayat tersimpan permanen, termasuk permohonan yang pernah ditolak (30 peristiwa terbaru).</p>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead><tr class="border-b border-zinc-200 text-zinc-500 dark:border-zinc-700">
                            <th class="py-2 pr-3">Waktu</th><th class="py-2 pr-3">Keputusan</th><th class="py-2 pr-3">Pelaksana</th><th class="py-2">Catatan</th>
                        </tr></thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($closeDecisions as $decision)
                                <tr>
                                    <td class="whitespace-nowrap py-2 pr-3">{{ $decision->decided_at?->format('d/m/Y H:i') }}</td>
                                    <td class="py-2 pr-3 font-medium">{{ ['requested' => 'Diajukan', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'][$decision->action] ?? $decision->action }}</td>
                                    <td class="py-2 pr-3">User #{{ $decision->actor_id ?? '-' }}</td>
                                    <td class="py-2">{{ $decision->notes ?: '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        {{-- Budget --}}
        <section id="anggaran" aria-labelledby="finance-budget-heading" class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-100 px-4 py-5 dark:border-zinc-800 sm:px-6">
                <div>
                    <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">01 / Perencanaan</p>
                    <h2 id="finance-budget-heading" class="mt-1 text-lg font-semibold text-zinc-900 dark:text-zinc-100">Rencana anggaran</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Alokasi per kategori untuk {{ $year->name }}.</p>
                </div>
                <span class="rounded-full bg-zinc-100 px-3 py-1 text-xs font-medium text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">{{ $budgets->count() }} kategori</span>
            </div>

            @if ($cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null && (auth()->user()?->can('gudep.manage') || auth()->user()?->can('gudep.finance.manage')))
                <details class="group border-b border-zinc-100 dark:border-zinc-800">
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-4 text-sm font-semibold text-emerald-700 hover:bg-zinc-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 dark:text-emerald-400 dark:hover:bg-zinc-800/50 sm:px-6">
                        <span>Tambah atau perbarui anggaran</span>
                        <span aria-hidden="true" class="text-lg transition-transform group-open:rotate-45">+</span>
                    </summary>
                    <form wire:submit="saveBudget" class="grid gap-4 bg-zinc-50/60 px-4 pb-5 pt-2 dark:bg-zinc-800/30 sm:px-6 md:grid-cols-2">
                        <div>
                            <label for="finance-budget-category" class="mb-1.5 block text-sm font-medium">Kategori anggaran <span class="text-red-600">*</span></label>
                            <input id="finance-budget-category" wire:model="budgetCategory" maxlength="100" required placeholder="Contoh: Latihan rutin"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                            @error('budgetCategory') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="finance-budget-amount" class="mb-1.5 block text-sm font-medium">Alokasi (Rp) <span class="text-red-600">*</span></label>
                            <input id="finance-budget-amount" wire:model="budgetAmount" type="number" inputmode="numeric" min="0" step="1" required placeholder="0"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                            @error('budgetAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="md:col-span-2">
                            <label for="finance-budget-notes" class="mb-1.5 block text-sm font-medium">Keterangan <span class="font-normal text-zinc-500">(opsional)</span></label>
                            <textarea id="finance-budget-notes" wire:model="budgetNotes" rows="2" maxlength="2000" placeholder="Keterangan alokasi anggaran"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900"></textarea>
                        </div>
                        <div class="md:col-span-2">
                            <button type="submit" wire:loading.attr="disabled" wire:target="saveBudget"
                                class="inline-flex items-center justify-center rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:opacity-50">
                                Simpan anggaran
                            </button>
                        </div>
                    </form>
                </details>
            @endif

            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/50 dark:text-zinc-400">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-semibold sm:px-6">Kategori</th>
                            <th scope="col" class="px-4 py-3 text-right font-semibold">Alokasi</th>
                            <th scope="col" class="px-4 py-3 text-right font-semibold">Realisasi</th>
                            <th scope="col" class="px-4 py-3 text-right font-semibold">Sisa / Selisih</th>
                            <th scope="col" class="hidden px-4 py-3 font-semibold md:table-cell sm:px-6">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($budgets as $budget)
                            <tr>
                                <td class="px-4 py-3 font-medium sm:px-6">{{ $budget->category }}</td>
                                @php
                                    $realized = (int) (collect($expenseByCategory)->first(fn ($amount, $category): bool => mb_strtolower(trim((string) $category)) === mb_strtolower(trim($budget->category)), 0));
                                    $remaining = (int) $budget->allocated_amount - $realized;
                                @endphp
                                <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums">Rp {{ number_format($budget->allocated_amount, 0, ',', '.') }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">Rp {{ number_format($realized, 0, ',', '.') }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums {{ $remaining < 0 ? 'text-red-600 dark:text-red-400' : 'text-zinc-900 dark:text-zinc-100' }}">Rp {{ number_format($remaining, 0, ',', '.') }}</td>
                                <td class="hidden px-4 py-3 text-zinc-500 dark:text-zinc-400 md:table-cell sm:px-6">{{ $budget->notes ?: '-' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-8 text-center text-zinc-500">Belum ada anggaran untuk tahun ajaran ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="border-t border-zinc-100 px-4 py-3 text-xs text-zinc-500 dark:border-zinc-800 dark:text-zinc-400 sm:px-6">Realisasi adalah seluruh pengeluaran yang sudah diposting pada kategori yang persis sama. Pengeluaran tanpa kategori anggaran tetap tercatat dalam Buku Kas, tetapi tidak masuk salah satu baris anggaran.</p>
        </section>

        {{-- Cash ledger --}}
        <section id="buku-kas" aria-labelledby="finance-ledger-heading" class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-100 px-4 py-5 dark:border-zinc-800 sm:px-6">
                <div>
                    <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">02 / Pencatatan</p>
                    <h2 id="finance-ledger-heading" class="mt-1 text-lg font-semibold text-zinc-900 dark:text-zinc-100">Buku kas</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Transaksi draf tidak dihitung dalam saldo sampai diposting.</p>
                </div>
                @can('reports.export')
                    <button type="button" wire:click="publishCashBook" wire:loading.attr="disabled" wire:target="publishCashBook"
                        class="rounded-lg border border-emerald-700 px-4 py-2.5 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 disabled:opacity-50 dark:text-emerald-400 dark:hover:bg-emerald-950">
                        Terbitkan buku kas PDF
                    </button>
                @endcan
            </div>

            @if ($cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null && (auth()->user()?->can('gudep.manage') || auth()->user()?->can('gudep.finance.manage')))
                <details id="cash-entry-form" @if ($editingCashId !== null) open @endif class="group border-b border-zinc-100 dark:border-zinc-800">
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-4 text-sm font-semibold text-emerald-700 hover:bg-zinc-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 dark:text-emerald-400 dark:hover:bg-zinc-800/50 sm:px-6">
                        <span>{{ $editingCashId !== null ? 'Edit draf transaksi #'.$editingCashId : 'Catat transaksi baru' }}</span>
                        <span aria-hidden="true" class="text-lg transition-transform group-open:rotate-45">+</span>
                    </summary>
                    <form x-on:submit.prevent="afterSave('saveCash')" class="space-y-5 bg-zinc-50/60 px-4 pb-5 pt-2 dark:bg-zinc-800/30 sm:px-6">
                        @if ($editingCashId !== null)
                            <div data-autosave-scope="{{ \App\Support\AutosaveChanges::scope('cash-draft', $editingCashId) }}">
                                <x-autosave-status />
                            </div>
                        @endif
                        <div class="grid gap-4 md:grid-cols-3">
                            <div>
                                <label for="finance-cash-direction" class="mb-1.5 block text-sm font-medium">Jenis transaksi</label>
                                <select id="finance-cash-direction" wire:model="cashDirection" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                    <option value="income">Penerimaan</option>
                                    <option value="expense">Pengeluaran</option>
                                </select>
                            </div>
                            <div>
                                <label for="finance-cash-date" class="mb-1.5 block text-sm font-medium">Tanggal <span class="text-red-600">*</span></label>
                                <input id="finance-cash-date" wire:model="cashDate" type="date" required class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                @error('cashDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="finance-cash-category" class="mb-1.5 block text-sm font-medium">Kategori <span class="text-red-600">*</span></label>
                                <select id="finance-cash-category" wire:model="cashCategory" required class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                    <option value="">Pilih kategori transaksi</option>
                                    @foreach ($cashCategoryOptions as $category)
                                        <option value="{{ $category }}">{{ $category }}</option>
                                    @endforeach
                                </select>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Kategori diambil dari anggaran dan transaksi sebelumnya. Untuk kategori baru, tambahkan dulu di Rencana Anggaran.</p>
                                @error('cashCategory') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <flux:input wire:model="cashFundingSource" label="Sumber dana" list="cash-funding-sources" />
                                <datalist id="cash-funding-sources">
                                    @foreach ($fundingSources as $source)
                                        <option value="{{ $source }}"></option>
                                    @endforeach
                                </datalist>
                            </div>
                            <div class="md:col-span-2">
                                <label for="finance-cash-description" class="mb-1.5 block text-sm font-medium">Uraian <span class="text-red-600">*</span></label>
                                <input id="finance-cash-description" @if ($editingCashId !== null)
                                    data-autosave-record="{{ $editingCashId }}" data-autosave-field="cashDescription"
                                    data-autosave-base="{{ json_encode($cashDescription) }}" value="{{ $cashDescription }}"
                                @else wire:model="cashDescription" @endif maxlength="255" required placeholder="Deskripsi transaksi" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                @error('cashDescription') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="finance-cash-amount" class="mb-1.5 block text-sm font-medium">Jumlah (Rp) <span class="text-red-600">*</span></label>
                                <input id="finance-cash-amount" @if ($editingCashId !== null)
                                    data-autosave-record="{{ $editingCashId }}" data-autosave-field="cashAmount"
                                    data-autosave-base="{{ json_encode((float) $cashAmount) }}" value="{{ $cashAmount }}"
                                @else wire:model="cashAmount" @endif type="number" min="1" step="1" inputmode="numeric" required placeholder="0" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                @error('cashAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="finance-cash-reference" class="mb-1.5 block text-sm font-medium">Nomor bukti <span class="font-normal text-zinc-500">(opsional)</span></label>
                                <input id="finance-cash-reference" @if ($editingCashId !== null)
                                    data-autosave-record="{{ $editingCashId }}" data-autosave-field="cashReference"
                                    data-autosave-base="{{ json_encode($cashReference) }}" value="{{ $cashReference }}"
                                @else wire:model="cashReference" @endif maxlength="100" placeholder="Nomor kuitansi / nota" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                            </div>
                            <div>
                                <label for="finance-cash-activity" class="mb-1.5 block text-sm font-medium">Kegiatan terkait</label>
                                <select id="finance-cash-activity" wire:model="cashActivityId" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                    <option value="">Tidak ditautkan</option>
                                    @foreach ($activities as $activity)
                                        <option value="{{ $activity->id }}">{{ $activity->title }}</option>
                                    @endforeach
                                </select>
                                @error('cashActivityId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            @can('inventory.view')
                                <div>
                                    <label for="finance-cash-item" class="mb-1.5 block text-sm font-medium">Referensi barang</label>
                                    <select id="finance-cash-item" wire:model="cashInventoryItemId" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                        <option value="">Tidak ditautkan</option>
                                        @foreach ($inventoryOptions as $item)
                                            <option value="{{ $item->id }}">{{ $item->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('cashInventoryItemId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>
                            @endcan
                            <div class="space-y-3 sm:col-span-2">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <flux:heading size="sm">Alokasi ke beberapa kegiatan</flux:heading>
                                    <flux:button size="sm" wire:click="addCashAllocation">Tambah alokasi</flux:button>
                                </div>
                                @foreach ($cashAllocations as $index => $allocation)
                                    <div wire:key="cash-allocation-{{ $index }}" class="grid items-end gap-2 sm:grid-cols-[1fr_1fr_1fr_auto]">
                                        <flux:select wire:model.live="cashAllocations.{{ $index }}.activity_id" label="Kegiatan">
                                            <option value="">Pilih kegiatan</option>
                                            @foreach ($activities as $activity)
                                                <option value="{{ $activity->id }}">{{ $activity->title }}</option>
                                            @endforeach
                                        </flux:select>
                                        <flux:select wire:model="cashAllocations.{{ $index }}.budget_key" label="Rincian RKAG">
                                            <option value="">Tanpa rincian RKAG</option>
                                            @foreach ($rkagAllocationOptions as $key => $item)
                                                    @if ((int) $allocation['activity_id'] === $item['activity'] || in_array((int) $allocation['activity_id'], $item['children'], true))
                                                    <option value="{{ $key }}">{{ $item['label'] }} · {{ $item['year'] }}</option>
                                                @endif
                                            @endforeach
                                        </flux:select>
                                        <flux:input wire:model="cashAllocations.{{ $index }}.amount" label="Alokasi (Rp)" type="number" min="1" />
                                        <flux:button size="sm" wire:click="removeCashAllocation({{ $index }})">Hapus</flux:button>
                                    </div>
                                @endforeach
                                @error('cashAllocations')<p role="alert" class="text-sm text-red-700 dark:text-red-400">{{ $message }}</p>@enderror
                                @if ($cashAllocations)
                                    <flux:text>Sisa nominal masuk ke kegiatan utama bila dipilih. Buku kas tetap mencatat satu transaksi.</flux:text>
                                @endif
                            </div>
                            <div class="md:col-span-3">
                                <label for="finance-cash-notes" class="mb-1.5 block text-sm font-medium">Catatan tambahan</label>
                                <textarea id="finance-cash-notes" @if ($editingCashId !== null)
                                    data-autosave-record="{{ $editingCashId }}" data-autosave-field="cashNotes"
                                    data-autosave-base="{{ json_encode($cashNotes) }}"
                                @else wire:model="cashNotes" @endif rows="2" maxlength="3000" placeholder="Informasi tambahan (opsional)"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">{{ $cashNotes }}</textarea>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                            <button type="submit" wire:loading.attr="disabled" wire:target="saveCash"
                                class="rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:opacity-50">{{ $editingCashId !== null ? 'Simpan perubahan draf' : 'Simpan sebagai draf' }}</button>
                            @if ($editingCashId !== null)
                                <button type="button" x-on:click="afterSave('cancelCashDraftEdit')" class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-medium dark:border-zinc-700">Batal edit</button>
                            @endif
                            <span class="text-xs text-zinc-500 dark:text-zinc-400">Draf tidak memengaruhi saldo buku kas.</span>
                        </div>
                    </form>
                </details>
            @endif

            @if ($cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null && (auth()->user()?->can('gudep.manage') || auth()->user()?->can('gudep.finance.manage')))
                <details class="group border-b border-zinc-100 dark:border-zinc-800">
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-4 text-sm font-semibold text-emerald-700 hover:bg-zinc-50 dark:text-emerald-400 dark:hover:bg-zinc-800/50 sm:px-6">
                        <span>Lampirkan nota atau kuitansi</span>
                        <span aria-hidden="true" class="text-lg transition-transform group-open:rotate-45">+</span>
                    </summary>
                    <form wire:submit="uploadCashEvidence" class="grid gap-4 bg-zinc-50/60 px-4 pb-5 pt-3 dark:bg-zinc-800/30 sm:px-6 md:grid-cols-3">
                        <div>
                            <label for="finance-receipt-entry" class="mb-1.5 block text-sm font-medium">Transaksi kas</label>
                            <select id="finance-receipt-entry" wire:model="receiptCashEntryId" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                <option value="">Pilih transaksi</option>
                                @foreach ($entries as $entry)
                                    <option value="{{ $entry->id }}">{{ $entry->occurred_at?->format('d/m/Y') }} · {{ $entry->description }} · Rp {{ number_format($entry->amount, 0, ',', '.') }}</option>
                                @endforeach
                            </select>
                            @error('receiptCashEntryId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <x-file-upload model="receiptAttachment" label="Bukti kas" :max-kb="8192" accept=".pdf,.jpg,.jpeg,.png" />
                        </div>
                        <div class="flex items-end">
                            <button type="submit" wire:loading.attr="disabled" wire:target="receiptAttachment,uploadCashEvidence" class="rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:opacity-50">Arsipkan bukti</button>
                        </div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400 md:col-span-3">Lampiran tersimpan privat. Mengunggah bukti baru tidak menghapus bukti sebelumnya. Pilih transaksi dari daftar yang sedang ditampilkan.</p>
                    </form>
                </details>
            @endif

            @if ($receivingCashEntry && $cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null)
                @can('inventory.stock.manage')
                    <form wire:submit="recordCashInventoryReceipt" class="space-y-3 border-b border-sky-200 bg-sky-50/70 px-4 py-5 dark:border-sky-900 dark:bg-sky-950/20 sm:px-6">
                        <div>
                            <h3 class="text-sm font-semibold">Terima barang dari pengeluaran kas #{{ $receivingCashEntry->id }}</h3>
                            <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">{{ $receivingCashEntry->description }}. Pencatatan ini menambah stok fisik, tidak membuat pengeluaran kas baru. Jika pengiriman bertahap, setiap penerimaan berikutnya dapat dicatat dari transaksi yang sama.</p>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <div>
                                <label for="cash-receipt-item" class="mb-1 block text-xs font-medium">Barang katalog (stok kuantitas)</label>
                                <select id="cash-receipt-item" wire:model="receivingItemId" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                    <option value="">Pilih barang</option>
                                    @foreach ($receivingItems as $item)
                                        <option value="{{ $item->id }}">{{ $item->item_code }} — {{ $item->name }}</option>
                                    @endforeach
                                </select>
                                @error('receivingItemId') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="cash-receipt-owner" class="mb-1 block text-xs font-medium">Pemilik</label>
                                <select id="cash-receipt-owner" wire:model="receivingOwnerId" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                    <option value="">Pilih pemilik</option>
                                    @foreach ($receivingOwners as $owner)
                                        <option value="{{ $owner->id }}">{{ $owner->display_name }}</option>
                                    @endforeach
                                </select>
                                @error('receivingOwnerId') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="cash-receipt-location" class="mb-1 block text-xs font-medium">Lokasi penyimpanan</label>
                                <select id="cash-receipt-location" wire:model="receivingLocationId" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                    <option value="">Pilih lokasi</option>
                                    @foreach ($receivingLocations as $location)
                                        <option value="{{ $location->id }}">{{ $location->name }}</option>
                                    @endforeach
                                </select>
                                @error('receivingLocationId') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="cash-receipt-quantity" class="mb-1 block text-xs font-medium">Jumlah diterima</label>
                                <input id="cash-receipt-quantity" type="number" min="0.001" step="0.001" wire:model="receivingQuantity" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                @error('receivingQuantity') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div class="space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <p class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">Barang tambahan (maksimal 10 jenis dalam satu penerimaan)</p>
                                <button type="button" wire:click="addReceivingItem" @disabled(count($receivingExtraItems) >= 9)
                                    class="rounded-lg border border-sky-500 px-3 py-1.5 text-xs font-semibold text-sky-800 disabled:opacity-40 dark:text-sky-300">+ Tambah barang lain</button>
                            </div>
                            @foreach ($receivingExtraItems as $index => $line)
                                <div wire:key="cash-receiving-extra-{{ $index }}" class="rounded-lg border border-sky-200 bg-white p-3 dark:border-sky-800 dark:bg-zinc-900">
                                    <div class="mb-2 flex items-center justify-between">
                                        <span class="text-xs font-semibold">Barang tambahan #{{ $index + 2 }}</span>
                                        <button type="button" wire:click="removeReceivingItem({{ $index }})" class="text-xs font-semibold text-red-700 dark:text-red-400">Hapus baris</button>
                                    </div>
                                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                        <div>
                                            <label for="cash-extra-item-{{ $index }}" class="mb-1 block text-xs font-medium">Barang</label>
                                            <select id="cash-extra-item-{{ $index }}" wire:model="receivingExtraItems.{{ $index }}.item_id" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                                <option value="">Pilih barang</option>
                                                @foreach ($receivingItems as $item)
                                                    <option value="{{ $item->id }}">{{ $item->item_code }} — {{ $item->name }}</option>
                                                @endforeach
                                            </select>
                                            @error('receivingExtraItems.'.$index.'.item_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <label for="cash-extra-owner-{{ $index }}" class="mb-1 block text-xs font-medium">Pemilik</label>
                                            <select id="cash-extra-owner-{{ $index }}" wire:model="receivingExtraItems.{{ $index }}.owner_id" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                                <option value="">Pilih pemilik</option>
                                                @foreach ($receivingOwners as $owner)
                                                    <option value="{{ $owner->id }}">{{ $owner->display_name }}</option>
                                                @endforeach
                                            </select>
                                            @error('receivingExtraItems.'.$index.'.owner_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <label for="cash-extra-location-{{ $index }}" class="mb-1 block text-xs font-medium">Lokasi</label>
                                            <select id="cash-extra-location-{{ $index }}" wire:model="receivingExtraItems.{{ $index }}.location_id" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                                <option value="">Pilih lokasi</option>
                                                @foreach ($receivingLocations as $location)
                                                    <option value="{{ $location->id }}">{{ $location->name }}</option>
                                                @endforeach
                                            </select>
                                            @error('receivingExtraItems.'.$index.'.location_id') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <label for="cash-extra-quantity-{{ $index }}" class="mb-1 block text-xs font-medium">Jumlah</label>
                                            <input id="cash-extra-quantity-{{ $index }}" type="number" min="0.001" step="0.001" required wire:model="receivingExtraItems.{{ $index }}.quantity" class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                            @error('receivingExtraItems.'.$index.'.quantity') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <label for="cash-receipt-notes" class="block text-xs font-medium">Catatan penerimaan (opsional)</label>
                        <textarea id="cash-receipt-notes" wire:model="receivingNotes" rows="2" maxlength="2000" class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900"></textarea>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" wire:confirm="Barang benar-benar sudah diterima? Barang dalam formulir ini disimpan sebagai satu batch. Jika barang datang di hari lain, catat batch berikutnya dari transaksi yang sama." wire:loading.attr="disabled" wire:target="recordCashInventoryReceipt" class="rounded-lg bg-sky-800 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Konfirmasi penerimaan stok</button>
                            <button type="button" wire:click="cancelInventoryReceipt" class="rounded-lg border border-zinc-300 px-4 py-2 text-sm">Batal</button>
                        </div>
                    </form>
                @endcan
            @endif

            @if ($correctionCashEntryId !== null && $correctionMovementId !== null && $cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null)
                @can('inventory.stock.manage')
                    <form wire:submit="correctInventoryReceipt" class="space-y-3 border-b border-amber-200 bg-amber-50 px-4 py-5 dark:border-amber-900 dark:bg-amber-950/20 sm:px-6">
                        <h3 class="text-sm font-semibold">Koreksi penerimaan stok · Kas #{{ $correctionCashEntryId }} / Pergerakan #{{ $correctionMovementId }}</h3>
                        <p class="text-xs text-zinc-600 dark:text-zinc-400">Stok akan dikurangi melalui pergerakan baru; catatan penerimaan lama tidak dihapus. Koreksi tidak dapat melebihi jumlah yang diterima atau stok yang tersedia.</p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label for="cash-stock-correction-qty" class="mb-1 block text-xs font-medium">Jumlah yang dikoreksi</label>
                                <input id="cash-stock-correction-qty" wire:model="correctionQuantity" type="number" step="0.001" min="0.001" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                @error('correctionQuantity') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="cash-stock-correction-reason" class="mb-1 block text-xs font-medium">Alasan koreksi (minimal 10 karakter)</label>
                                <textarea id="cash-stock-correction-reason" wire:model="correctionReason" maxlength="1000" rows="2" required class="w-full rounded-lg border border-zinc-300 bg-white p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900"></textarea>
                                @error('correctionReason') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" wire:confirm="Catat koreksi stok dengan jejak audit? Penerimaan sebelumnya tidak dihapus." wire:loading.attr="disabled" wire:target="correctInventoryReceipt" class="rounded-lg bg-amber-800 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Catat koreksi stok</button>
                            <button type="button" wire:click="cancelInventoryReceiptCorrection" class="rounded-lg border border-zinc-300 px-4 py-2 text-sm">Batal</button>
                        </div>
                    </form>
                @endcan
            @endif

            @if ($reversalSelectedEntry && $cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null && (auth()->user()?->can('gudep.finance.manage') || auth()->user()?->can('gudep.manage')))
                <form wire:submit="reverseCash" class="space-y-3 border-b border-amber-200 bg-amber-50/70 px-4 py-5 dark:border-amber-900 dark:bg-amber-950/30 sm:px-6">
                    <div>
                        <h3 class="text-sm font-semibold text-amber-900 dark:text-amber-200">Koreksi transaksi #{{ $reversalSelectedEntry->id }}</h3>
                        <p class="mt-1 text-xs text-amber-800 dark:text-amber-300">{{ $reversalSelectedEntry->description }} · Rp {{ number_format($reversalSelectedEntry->amount, 0, ',', '.') }}</p>
                        <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">Transaksi asli tidak dihapus. Pembalikan masuk sebagai entri baru yang diposting dan dapat ditelusuri.</p>
                    </div>
                    <div>
                        <label for="finance-reversal-reason" class="mb-1.5 block text-sm font-medium">Alasan koreksi (minimal 10 karakter)</label>
                        <textarea id="finance-reversal-reason" wire:model="reversalReason" rows="2" maxlength="1000" required class="w-full rounded-lg border border-amber-300 bg-white px-3 py-2.5 text-sm dark:border-amber-800 dark:bg-zinc-900" placeholder="Jelaskan alasan pembalikan transaksi..."></textarea>
                        @error('reversalReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" wire:confirm="Buat transaksi pembalik resmi? Transaksi asli tetap tersimpan." wire:loading.attr="disabled" wire:target="reverseCash" class="rounded-lg bg-amber-800 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-900 disabled:opacity-50">Konfirmasi pembalikan</button>
                </form>
            @endif

            <div class="space-y-3 border-b border-zinc-100 px-4 py-4 dark:border-zinc-800 sm:px-6">
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="sm:col-span-2">
                        <label for="finance-ledger-search" class="mb-1.5 block text-xs font-medium text-zinc-600 dark:text-zinc-300">Cari transaksi</label>
                        <input id="finance-ledger-search" type="search" wire:model.live.debounce.350ms="ledgerSearch"
                            placeholder="Cari uraian, kategori, atau nomor bukti..."
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                    </div>
                    <div>
                        <label for="finance-ledger-direction" class="mb-1.5 block text-xs font-medium text-zinc-600 dark:text-zinc-300">Jenis transaksi</label>
                        <select id="finance-ledger-direction" wire:model.live="ledgerDirection"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                            <option value="all">Semua jenis</option>
                            <option value="income">Penerimaan</option>
                            <option value="expense">Pengeluaran</option>
                        </select>
                    </div>
                    <div>
                        <label for="finance-ledger-status" class="mb-1.5 block text-xs font-medium text-zinc-600 dark:text-zinc-300">Status</label>
                        <select id="finance-ledger-status" wire:model.live="ledgerStatus"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                            <option value="all">Semua status</option>
                            <option value="draft">Draf</option>
                            <option value="posted">Tercatat</option>
                        </select>
                    </div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                    <span>Menampilkan {{ $entries->count() }} dari {{ number_format($ledgerMatches, 0, ',', '.') }} transaksi yang sesuai (maksimum 100 baris).</span>
                    <button type="button" wire:click="clearLedgerFilters" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Reset filter</button>
                </div>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">Filter hanya mengubah tabel, bukan angka ringkasan saldo atau isi PDF resmi. Pembalikan dan transaksi asli ditampilkan sebagai jejak audit.</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/50 dark:text-zinc-400">
                        <tr>
                            <th scope="col" class="whitespace-nowrap px-4 py-3 font-semibold sm:px-6">Tanggal</th>
                            <th scope="col" class="min-w-48 px-4 py-3 font-semibold">Transaksi</th>
                            <th scope="col" class="px-4 py-3 font-semibold">Jenis</th>
                            <th scope="col" class="whitespace-nowrap px-4 py-3 text-right font-semibold">Jumlah</th>
                            <th scope="col" class="px-4 py-3 font-semibold sm:px-6">Status / Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($entries as $entry)
                            <tr wire:key="cash-{{ $entry->id }}" class="align-top transition hover:bg-zinc-50/70 dark:hover:bg-zinc-800/40">
                                <td class="whitespace-nowrap px-4 py-4 text-zinc-600 dark:text-zinc-300 sm:px-6">{{ $entry->occurred_at?->format('d/m/Y') }}</td>
                                <td class="px-4 py-4">
                                    <p class="font-medium text-zinc-900 dark:text-zinc-100">{{ $entry->description }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $entry->category }} @if ($entry->reference_number) · {{ $entry->reference_number }} @endif</p>
                                    @foreach ($entry->evidences as $evidence)
                                        <a href="{{ route('administration.finance.evidence.download', $evidence->id) }}" class="mt-1 block text-xs font-medium text-emerald-700 hover:underline dark:text-emerald-400">Bukti: {{ $evidence->original_filename }}</a>
                                    @endforeach
                                </td>
                                <td class="px-4 py-4">
                                    @if ($entry->direction === 'income')
                                        <span class="inline-flex rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">Masuk</span>
                                    @else
                                        <span class="inline-flex rounded-full bg-zinc-100 px-2.5 py-1 text-xs font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">Keluar</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-4 py-4 text-right font-semibold tabular-nums {{ $entry->direction === 'income' ? 'text-emerald-700 dark:text-emerald-400' : 'text-zinc-900 dark:text-zinc-100' }}">
                                    {{ $entry->direction === 'income' ? '+' : '−' }}
                                    <span @if ($entry->status === 'draft') data-autosave-result="{{ $entry->id }}" @endif>Rp {{ number_format($entry->amount, 0, ',', '.') }}</span>
                                    @if ($activityContext && $entry->allocations->isNotEmpty())
                                        <span class="block text-xs font-normal">Bagian lingkup kegiatan Rp{{ number_format($entry->amountForActivities($financeActivityIds), 0, ',', '.') }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-4 sm:px-6">
                                    @if ($entry->status === 'posted')
                                        <span class="inline-flex rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">Tercatat</span>
                                        @if ($entry->inventoryReceipt)
                                            <span class="mt-1 block text-xs text-sky-700 dark:text-sky-300">Stok diterima · {{ 1 + $entry->inventoryReceipt->additionalItems->count() }} pergerakan masuk</span>
                                            @if ($cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null)
                                                @can('inventory.stock.manage')
                                                    <button type="button" wire:click="selectInventoryReceiptCorrection({{ $entry->id }}, {{ $entry->inventoryReceipt->inventory_stock_movement_id }})" class="mt-1 block text-xs font-semibold text-amber-800 hover:underline dark:text-amber-300">Koreksi pergerakan #{{ $entry->inventoryReceipt->inventory_stock_movement_id }}</button>
                                                    @foreach ($entry->inventoryReceipt->additionalItems as $extra)
                                                        <button type="button" wire:click="selectInventoryReceiptCorrection({{ $entry->id }}, {{ $extra->inventory_stock_movement_id }})" class="mt-1 block text-xs font-semibold text-amber-800 hover:underline dark:text-amber-300">Koreksi pergerakan #{{ $extra->inventory_stock_movement_id }}</button>
                                                    @endforeach
                                                @endcan
                                            @endif
                                            @if ($entry->inventoryReceipt->corrections->isNotEmpty())
                                                <span class="mt-1 block text-xs text-zinc-500">{{ $entry->inventoryReceipt->corrections->count() }} riwayat koreksi stok</span>
                                            @endif
                                        @endif
                                        @if ($entry->direction === 'expense' && $entry->reversal_of_id === null && ! $entry->reversals_exists && $cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null && (auth()->user()?->can('gudep.manage') || auth()->user()?->can('gudep.finance.manage')))
                                            @can('inventory.stock.manage')
                                                <button type="button" wire:click="selectCashForInventoryReceipt({{ $entry->id }})" class="mt-2 block text-xs font-semibold text-sky-700 hover:underline dark:text-sky-300">{{ $entry->inventoryReceipt ? 'Catat penerimaan berikutnya' : 'Catat penerimaan barang' }}</button>
                                            @endcan
                                        @endif
                                        @if ($entry->reversal_of_id !== null)
                                            <span class="mt-1 block text-xs text-amber-700 dark:text-amber-300">Pembalikan #{{ $entry->reversal_of_id }}</span>
                                            <span class="mt-1 block text-xs text-zinc-500">{{ $entry->reversal_reason }}</span>
                                        @elseif ($entry->reversals_exists)
                                            <span class="mt-1 block text-xs text-amber-700 dark:text-amber-300">Sudah dibalik</span>
                                        @elseif ($entry->inventoryReceipt)
                                            <span class="mt-1 block text-xs text-zinc-500 dark:text-zinc-400">Koreksi penerimaan inventaris harus ditangani sebelum pembalikan kas.</span>
                                        @elseif ($cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null && (auth()->user()?->can('gudep.finance.manage') || auth()->user()?->can('gudep.manage')))
                                            <button type="button" wire:click="selectCashForReversal({{ $entry->id }})" class="mt-2 block text-xs font-semibold text-amber-700 hover:underline dark:text-amber-300">Ajukan pembalikan</button>
                                        @endif
                                    @else
                                        <span class="inline-flex rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800 dark:bg-amber-950 dark:text-amber-300">Draf</span>
                                        @if ($cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null && (auth()->user()?->can('gudep.manage') || auth()->user()?->can('gudep.finance.manage')))
                                            <button type="button" x-on:click="afterSave('editCashDraft', {{ $entry->id }})" class="mt-2 block text-xs font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Edit draf</button>
                                            <button type="button" wire:click="deleteCashDraft({{ $entry->id }})" wire:confirm="Hapus draf transaksi ini? Tindakan ini tidak dapat dibatalkan." class="mt-2 block text-xs font-semibold text-red-700 hover:underline dark:text-red-400">Batalkan / hapus draf</button>
                                        @endif
                                        @if ($cashPeriod?->status !== 'closed' && $cashPeriod?->close_requested_at === null && (auth()->user()?->can('gudep.manage') || auth()->user()?->can('gudep.finance.manage')))
                                            <button type="button" @if ($editingCashId !== $entry->id) data-autosave-confirm="{{ json_encode([\App\Support\AutosaveChanges::scope('cash-draft', $entry->id)]) }}" @endif
                                                x-on:click="if (confirm('Posting transaksi ini ke buku kas?')) afterSave('postCash', {{ $entry->id }})" wire:loading.attr="disabled" wire:target="postCash({{ $entry->id }})"
                                                class="mt-2 block rounded-md border border-emerald-600 px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-50 disabled:opacity-50 dark:text-emerald-400 dark:hover:bg-emerald-950">
                                                Posting transaksi
                                            </button>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-10 text-center text-zinc-500">Tidak ada transaksi yang sesuai. Ubah atau reset filter untuk melihat transaksi lain.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Existing inventory read-only summary --}}
        <section id="sarana" aria-labelledby="finance-inventory-heading" class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
            <div class="border-b border-zinc-100 px-4 py-5 dark:border-zinc-800 sm:px-6">
                <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">03 / Inventaris</p>
                <h2 id="finance-inventory-heading" class="mt-1 text-lg font-semibold text-zinc-900 dark:text-zinc-100">Sarana milik Gudep</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Ringkasan dari modul Inventaris. Transaksi peminjaman, pengembalian, dan perubahan stok dikelola di sana.</p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Barang milik sekolah tersedia untuk Gudep, tetapi kepemilikannya tidak otomatis berpindah. Pilih filter untuk membedakannya.</p>
            </div>
            @can('inventory.view')
                <div class="flex flex-wrap items-center gap-3 px-4 pt-5 sm:px-6">
                    <label for="finance-inventory-scope" class="text-sm font-medium">Cakupan inventaris</label>
                    <select id="finance-inventory-scope" wire:model.live="inventoryScope" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                        <option value="all">Sekolah + Gudep</option>
                        <option value="gudep">Khusus milik Gudep</option>
                    </select>
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ $inventoryOwners->count() }} pemilik inventaris sekolah/Gudep terdaftar</span>
                </div>
                <div class="grid gap-3 p-4 sm:grid-cols-3 sm:p-6">
                    <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/60"><p class="text-xs text-zinc-500 dark:text-zinc-400">Barang pada katalog sekolah</p><p class="mt-1 text-2xl font-semibold tabular-nums">{{ $catalogCount }}</p></div>
                    <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/60"><p class="text-xs text-zinc-500 dark:text-zinc-400">Aset terdaftar di lingkup ini</p><p class="mt-1 text-2xl font-semibold tabular-nums">{{ $assetTotal }}</p></div>
                    <div class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/60"><p class="text-xs text-zinc-500 dark:text-zinc-400">Baris stok di lingkup ini</p><p class="mt-1 text-2xl font-semibold tabular-nums">{{ $stockTotal }}</p></div>
                </div>
                <div class="px-4 pb-4 text-xs text-zinc-500 dark:text-zinc-400 sm:px-6">
                    {{ $unassignedCatalogCount }} barang katalog belum memiliki aset atau stok pada pemilik mana pun. Peminjaman terkait: {{ $loanCount ?? 0 }}.
                </div>
                @if ($unassignedCatalogCount > 0)
                    <details class="mx-4 mb-4 rounded-xl border border-amber-200 p-4 text-sm dark:border-amber-900 sm:mx-6">
                        <summary class="cursor-pointer font-medium text-amber-800 dark:text-amber-300">Barang katalog yang belum tercatat kepemilikan / stok</summary>
                        <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Barang pada katalog saja belum berarti telah tersedia untuk dipinjam. Tetapkan pemilik dan catat aset atau penerimaan stok melalui modul Inventaris.</p>
                        <ul class="mt-3 space-y-1 text-xs text-zinc-700 dark:text-zinc-300">
                            @foreach ($unassignedCatalogItems as $item)
                                <li>{{ $item->item_code }} — {{ $item->name }}</li>
                            @endforeach
                        </ul>
                        @if ($unassignedCatalogCount > $unassignedCatalogItems->count())
                            <p class="mt-2 text-xs text-zinc-500">Menampilkan 15 barang pertama.</p>
                        @endif
                    </details>
                @endif
                <div class="flex flex-wrap gap-3 px-4 pb-5 sm:px-6">
                    <a href="{{ route('inventory.index') }}" wire:navigate class="rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800">Kelola inventaris</a>
                    <a href="{{ route('inventory.loans.index') }}" wire:navigate class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-medium hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">Transaksi peminjaman</a>
                </div>
                <div class="grid border-t border-zinc-100 dark:border-zinc-800 md:grid-cols-2">
                    <div class="p-4 sm:p-6">
                        <h3 class="mb-3 text-sm font-semibold">Daftar aset</h3>
                        <ul class="space-y-2 text-sm">
                            @forelse ($assets as $asset)
                                <li class="flex justify-between gap-3 rounded-lg border border-zinc-100 p-3 dark:border-zinc-800">
                                    <span class="min-w-0"><span class="block truncate font-medium">{{ $asset->item?->name ?? 'Barang tanpa nama' }}</span><span class="block text-xs text-zinc-500">{{ $asset->owner?->display_name }}</span></span>
                                    <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ $asset->asset_code }}</span>
                                </li>
                            @empty
                                <li class="rounded-lg border border-dashed border-zinc-200 p-5 text-center text-zinc-500 dark:border-zinc-700">Belum ada aset dalam lingkup kepemilikan yang dipilih.</li>
                            @endforelse
                        </ul>
                    </div>
                    <div class="border-t border-zinc-100 p-4 dark:border-zinc-800 sm:p-6 md:border-l md:border-t-0">
                        <h3 class="mb-3 text-sm font-semibold">Stok barang</h3>
                        <ul class="space-y-2 text-sm">
                            @forelse ($stocks as $stock)
                                <li class="flex items-center justify-between gap-3 rounded-lg border border-zinc-100 p-3 dark:border-zinc-800">
                                    <span class="min-w-0"><span class="block truncate font-medium">{{ $stock->item?->name ?? 'Barang tanpa nama' }}</span><span class="block text-xs text-zinc-500">{{ $stock->owner?->display_name }}</span></span>
                                    <span class="shrink-0 font-semibold tabular-nums">{{ $stock->quantity_on_hand }} <span class="font-normal text-zinc-500">{{ $stock->item?->unit }}</span></span>
                                </li>
                            @empty
                                <li class="rounded-lg border border-dashed border-zinc-200 p-5 text-center text-zinc-500 dark:border-zinc-700">Belum ada stok dalam lingkup kepemilikan yang dipilih.</li>
                            @endforelse
                        </ul>
                    </div>
                </div>
                <div class="border-t border-zinc-100 p-4 dark:border-zinc-800 sm:p-6">
                    <h3 class="text-sm font-semibold">Riwayat penerimaan yang terhubung ke Buku Kas</h3>
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Menampilkan maksimal 30 transaksi kas terbaru pada Gudep dan tahun ajaran terpilih. Penerimaan dan koreksi tidak mengubah nilai kas.</p>
                    <div class="mt-3 space-y-3">
                        @forelse ($inventoryReceiptHistory as $cashEntry)
                            @php($receipt = $cashEntry->inventoryReceipt)
                            <div wire:key="finance-receipt-history-{{ $cashEntry->id }}" class="rounded-xl border border-zinc-200 p-3 text-sm dark:border-zinc-700">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="font-semibold">Kas #{{ $cashEntry->id }} · {{ $cashEntry->description }}</p>
                                    <span class="text-xs text-zinc-500">{{ $cashEntry->occurred_at?->format('d/m/Y') }}</span>
                                </div>
                                <p class="mt-1 text-xs text-zinc-500">Pengeluaran Rp {{ number_format($cashEntry->amount, 0, ',', '.') }} · {{ 1 + $receipt->additionalItems->count() }} pergerakan masuk · {{ $receipt->corrections->count() }} koreksi</p>
                                <ul class="mt-2 space-y-1 text-xs">
                                    <li>Masuk #{{ $receipt->inventory_stock_movement_id }}: {{ $receipt->movement?->item?->name ?? 'Barang tidak tersedia' }} · {{ $receipt->movement?->quantity }} {{ $receipt->movement?->item?->unit }}</li>
                                    @foreach ($receipt->additionalItems as $line)
                                        <li>Masuk #{{ $line->inventory_stock_movement_id }}: {{ $line->movement?->item?->name ?? 'Barang tidak tersedia' }} · {{ $line->movement?->quantity }} {{ $line->movement?->item?->unit }}</li>
                                    @endforeach
                                    @foreach ($receipt->corrections as $correction)
                                        <li class="text-amber-800 dark:text-amber-300">Koreksi #{{ $correction->correction_stock_movement_id }} atas pergerakan #{{ $correction->original_stock_movement_id }}: −{{ $correction->quantity }} · {{ $correction->reason }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @empty
                            <p class="rounded-lg border border-dashed border-zinc-200 p-4 text-center text-xs text-zinc-500 dark:border-zinc-700">Belum ada penerimaan inventaris yang terhubung dengan pengeluaran kas pada tahun ajaran ini.</p>
                        @endforelse
                    </div>
                </div>
                <p class="border-t border-zinc-100 px-4 py-3 text-xs text-zinc-500 dark:border-zinc-800 dark:text-zinc-400 sm:px-6">Maksimum 100 aset dan 100 baris stok ditampilkan. Angka ini bukan total keseluruhan jika data lebih banyak.</p>
            @else
                <div class="p-6 text-sm text-zinc-500 dark:text-zinc-400">Detail sarana hanya tersedia untuk pengguna dengan izin melihat inventaris.</div>
            @endcan
        </section>
    @else
        <div class="rounded-2xl border border-dashed border-zinc-300 bg-zinc-50 px-5 py-12 text-center dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-lg font-semibold">Pilih lingkup administrasi</h2>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">Pilih Gugusdepan dan tahun ajaran pada bagian atas untuk menampilkan anggaran, buku kas, serta sarana.</p>
        </div>
    @endif
</div>
