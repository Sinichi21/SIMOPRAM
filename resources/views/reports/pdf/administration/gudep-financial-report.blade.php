@php $money = fn ($amount) => 'Rp '.number_format((int) $amount, 0, ',', '.'); @endphp
<h1 style="font-size:15pt;text-align:center">{{ $report->title() }}</h1>
<p style="text-align:center">{{ $snapshot['gudep'] }} · Tahun pelajaran {{ $snapshot['academic_year'] }}<br>
    Periode {{ $snapshot['starts_on'] }}–{{ $snapshot['ends_on'] }} · Versi {{ $report->version }}</p>
@if ($snapshot['category'])
    <p>Kategori {{ $snapshot['category'] }}</p>
@endif
@if ($snapshot['funding_source'])
    <p>Sumber dana {{ $snapshot['funding_source'] }}</p>
@endif
@if (!empty($snapshot['activity_sources']))
    <p>Lingkup laporan · {{ implode(', ', array_column($snapshot['activity_sources'], 'title')) }}</p>
@endif
<h2 style="font-size:11pt">Ringkasan keuangan</h2>
<table style="width:100%;border-collapse:collapse" border="1" cellpadding="5">
    @if ($snapshot['opening'] !== null)
        <tr><td>Saldo awal periode</td><td align="right">{{ $money($snapshot['opening']) }}</td></tr>
    @endif
    <tr><td>Penerimaan bersih</td><td align="right">{{ $money($snapshot['totals']['income']) }}</td></tr>
    <tr><td>Pengeluaran bersih</td><td align="right">{{ $money($snapshot['totals']['expense']) }}</td></tr>
    <tr><td>{{ $snapshot['closing'] === null ? 'Selisih penerimaan dan pengeluaran' : 'Saldo kas akhir' }}</td>
        <td align="right">{{ $money($snapshot['closing'] ?? ($snapshot['totals']['income'] - $snapshot['totals']['expense'])) }}</td></tr>
</table>
<h2 style="font-size:11pt">Anggaran dan realisasi</h2>
<table style="width:100%;border-collapse:collapse;font-size:9pt" border="1" cellpadding="5">
    <thead><tr><th>Komponen</th><th>Anggaran</th><th>Realisasi</th><th>Sisa anggaran</th></tr></thead>
    <tbody>
        @forelse ($snapshot['comparison'] as $row)
            <tr><td>{{ $row['label'] }}</td><td align="right">{{ $row['budget'] === null ? 'Belum dialokasikan' : $money($row['budget']) }}</td><td align="right">{{ $money($row['expense']) }}</td><td align="right">{{ $row['budget'] === null ? '—' : $money($row['budget'] - $row['expense']) }}</td></tr>
        @empty
            <tr><td colspan="4">Belum ada rincian pada lingkup laporan ini.</td></tr>
        @endforelse
    </tbody>
</table>
@if ($format !== 'summary')
    <h2 style="font-size:11pt">Rincian transaksi posted</h2>
    <table style="width:100%;border-collapse:collapse;font-size:8.5pt" border="1" cellpadding="5">
        <thead><tr><th>No. transaksi</th><th>Tanggal</th><th>Uraian</th><th>Penerimaan</th><th>Pengeluaran</th></tr></thead>
        <tbody>
            @forelse ($snapshot['rows'] as $row)
                <tr><td>{{ $row['id'] }}</td><td>{{ $row['date'] }}</td><td>{{ $row['description'] }}{{ $row['reversal_of_id'] ? ' (pembalikan #'.$row['reversal_of_id'].')' : '' }}</td>
                    <td align="right">{{ $row['direction'] === 'income' ? $money($row['amount']) : '—' }}</td><td align="right">{{ $row['direction'] === 'expense' ? $money($row['amount']) : '—' }}</td></tr>
            @empty
                <tr><td colspan="5">Belum ada transaksi posted dalam lingkup laporan.</td></tr>
            @endforelse
        </tbody>
    </table>
@endif
@if ($report->notes || $snapshot['warnings'])
    <h2 style="font-size:11pt">Catatan pertanggungjawaban</h2>
    @if ($report->notes)
        <p style="white-space:pre-line">{{ $report->notes }}</p>
    @endif
    @foreach ($snapshot['warnings'] as $warning)
        <p>{{ $warning }}</p>
    @endforeach
@endif
@if ($report->approved_at)
    <div style="page-break-inside:avoid">
        <h2 style="font-size:11pt">Pengesahan</h2>
        <p>Disetujui pada {{ $report->approved_at->timezone('Asia/Makassar')->format('d/m/Y H:i') }} WITA.</p>
        <p>{{ $snapshot['approver'] }}</p>
    </div>
@endif
@if ($format === 'evidence')
    <h2 style="font-size:11pt">Bukti transaksi</h2>
    <p style="font-size:8pt">Bukti yang dapat dirender ditampilkan di bawah. Berkas lainnya tetap tercatat sebagai referensi arsip.</p>
        @forelse (collect($snapshot['rows'])->filter(fn ($row) => filled($row['evidence'])) as $row)
            @foreach ($row['evidence'] as $entry)
                <div style="page-break-inside:avoid;margin-bottom:10pt">
                    <p>Transaksi #{{ $row['id'] }} · {{ $entry['original_filename'] }}</p>
                    @if (isset($images[$entry['id']]))
                        <img src="{{ $images[$entry['id']] }}" alt="Bukti transaksi" style="max-width:95%;max-height:125mm">
                    @endif
                </div>
            @endforeach
        @empty
            <p>Belum ada bukti dalam lingkup laporan ini.</p>
        @endforelse
@endif
