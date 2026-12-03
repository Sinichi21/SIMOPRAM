@php $rupiah = fn ($amount) => 'Rp '.number_format((int) $amount, 0, ',', '.'); @endphp
<h1 style="font-size:15pt;text-align:center">{{ $plan->title }}</h1>
<p style="text-align:center">{{ $plan->scoutGroup->name }} · Tahun anggaran {{ $plan->budget_year }}<br>
    Tahun pelajaran {{ $plan->academicYear->name }}{{ $plan->semester ? ' · '.$plan->semester->name : '' }} · Versi {{ $revision->version }}</p>
@if ($revision->notes)
    <h2 style="font-size:11pt">Dasar penyusunan dan catatan</h2>
    <p style="white-space:pre-line">{{ $revision->notes }}</p>
@endif
@foreach (['income' => 'Rencana penerimaan', 'expense' => 'Rencana kegiatan dan pengeluaran'] as $direction => $label)
    <h2 style="font-size:11pt">{{ $label }}</h2>
    <table style="width:100%;border-collapse:collapse;font-size:8.5pt" border="1" cellpadding="5">
        <thead><tr><th>Rencana dan kebutuhan</th><th>Volume</th><th>Frekuensi</th><th>Harga satuan</th><th>Jumlah</th></tr></thead>
        <tbody>
        @forelse (collect($revision->entries)->where('direction', $direction) as $entry)
            <tr style="background:#f4f4f5">
                <td colspan="4"><strong>{{ $entry['description'] }}</strong>
                    @if ($entry['funding_source'] || $entry['category'])
                        <br>{{ collect([$entry['funding_source'], $entry['category']])->filter()->implode(' · ') }}
                    @endif
                    @foreach ($entry['subactivity_allocations'] ?? [] as $subactivityId => $share)
                        <br>Alokasi {{ $entry['subactivity_labels'][$subactivityId] ?? 'subkegiatan' }} · {{ $rupiah($share) }}
                    @endforeach
                </td>
                <td align="right">{{ $rupiah($entry['amount']) }}</td>
            </tr>
            @foreach ($entry['components'] as $line)
                <tr><td>{{ $line['description'] }}</td><td>{{ $line['volume'] }} {{ $line['unit'] }}</td><td align="right">{{ $line['frequency'] ?? 1 }}</td><td align="right">{{ $rupiah($line['unit_price']) }}</td><td align="right">{{ $rupiah($line['subtotal']) }}</td></tr>
            @endforeach
        @empty
            <tr><td colspan="5">Belum ada rencana.</td></tr>
        @endforelse
        <tr><td colspan="4"><strong>Total {{ $direction === 'income' ? 'penerimaan' : 'pengeluaran' }}</strong></td><td align="right"><strong>{{ $rupiah($direction === 'income' ? $revision->planned_income : $revision->planned_expense) }}</strong></td></tr>
        </tbody>
    </table>
@endforeach
<p>Selisih rencana penerimaan dan pengeluaran {{ $rupiah($revision->planned_income - $revision->planned_expense) }}.</p>
@if ($revision->approved_at)
    <div style="page-break-inside:avoid">
        <h2 style="font-size:11pt">Pengesahan</h2>
        <p>Disetujui pada {{ $revision->approved_at->timezone('Asia/Makassar')->format('d/m/Y H:i') }} WITA.</p>
        <p>{{ $revision->approved_name }}</p>
    </div>
@endif
