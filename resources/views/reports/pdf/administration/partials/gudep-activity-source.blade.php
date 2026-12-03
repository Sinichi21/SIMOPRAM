@switch($source)
    @case('identity')
        <dl>
            <dt>Kegiatan</dt><dd>{{ $data['identity']['title'] }}</dd>
            <dt>Gugus Depan dan peran</dt><dd>{{ $data['identity']['gudep'] }} · {{ $data['identity']['role'] }}</dd>
            <dt>Lokasi</dt><dd>{{ $data['identity']['location'] ?: 'Belum tercatat' }}</dd>
            <dt>Waktu</dt><dd>{{ $data['identity']['start'] ?? '—' }} sampai {{ $data['identity']['end'] ?? '—' }} WITA</dd>
        </dl>
        @break
    @case('planning')
        @if ($data['planning']['programs'])
            <p>Program terkait — {{ implode(', ', $data['planning']['programs']) }}</p>
        @endif
        @if ($data['planning']['subactivities'])
            <ul>
                @foreach ($data['planning']['subactivities'] as $event)
                    <li>{{ $event['title'] }}{{ $event['date'] ? ' · '.$event['date'] : '' }}</li>
                @endforeach
            </ul>
        @endif
        @if (!$data['planning']['programs'] && !$data['planning']['subactivities'])
            <p>Program terkait dan subkegiatan belum tercatat.</p>
        @endif
        @break
    @case('execution')
        @php $participants = $data['execution']['participants']; @endphp
        <p>Peserta terdaftar {{ count($participants) }} orang.</p>
        @if ($data['execution']['attendance'])
            <ul>
                @foreach ($data['execution']['attendance'] as $state => $count)
                    <li>{{ ['present' => 'Hadir', 'late' => 'Terlambat', 'sick' => 'Sakit', 'excused' => 'Izin', 'absent' => 'Alpa'][$state] ?? ucfirst($state) }} · {{ $count }} catatan kehadiran</li>
                @endforeach
            </ul>
        @endif
        @if ($data['execution']['journal'])
            <p style="white-space:pre-line">{{ $data['execution']['journal'] }}</p>
        @endif
        @if ($participants && !($compactView ?? false))
            <table style="width:100%;border-collapse:collapse;font-size:8.5pt" border="1" cellpadding="4">
                <thead><tr><th>Nama peserta</th><th>Peran</th></tr></thead>
                <tbody>
                    @foreach ($participants as $participant)
                        <tr><td>{{ $participant['name'] }}</td><td>{{ ['participant' => 'Peserta', 'coach' => 'Pembina', 'companion' => 'Pendamping'][$participant['role']] ?? $participant['role'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        @break
    @case('results')
        @if ($data['results']['journal_results'])<p>{{ $data['results']['journal_results'] }}</p>@endif
        @if ($data['results']['journal_evaluation'])<p>Evaluasi — {{ $data['results']['journal_evaluation'] }}</p>@endif
        @foreach ($data['results']['recaps'] as $recap)
            <p>Rekap final {{ $recap['name'] }}</p>
            @if ($recap['awards'])
                <ul>
                    @foreach ($recap['awards'] as $award)
                        <li>{{ $award['name'] }}{{ $award['winners'] ? ' — '.implode(', ', $award['winners']) : '' }}</li>
                    @endforeach
                </ul>
            @endif
        @endforeach
        @foreach ($data['results']['forms'] ?? [] as $result)
            <p>{{ $result['title'] }} · Peringkat teratas {{ implode(', ', $result['leaders']) }} ({{ $result['score'] }})</p>
        @endforeach
        @if (!$data['results']['journal_results'] && !$data['results']['journal_evaluation'] && !$data['results']['recaps'] && empty($data['results']['forms']))
            <p>Hasil dan evaluasi dari sumber belum tercatat.</p>
        @endif
        @break
    @case('finance')
        @if (isset($data['finance_rollup']))
            <p>Lingkup kegiatan · Anggaran Rp{{ number_format($data['finance_rollup']['budget'], 0, ',', '.') }} · Penerimaan Rp{{ number_format($data['finance_rollup']['income'], 0, ',', '.') }} · Realisasi Rp{{ number_format($data['finance_rollup']['expense'], 0, ',', '.') }}</p>
        @endif
        @if ($finance['totals'] ?? null)
            <p>LPJ Keuangan versi {{ $finance['version'] }} · Penerimaan Rp{{ number_format($finance['totals']['income'], 0, ',', '.') }} · Pengeluaran Rp{{ number_format($finance['totals']['expense'], 0, ',', '.') }}</p>
            @if ($finance['code'] ?? null)
                @if ($compactView ?? false)
                    @can('gudep.finance.view')
                        <a href="{{ route('reports.published-documents.show', ['code' => $finance['code']]) }}">Buka dokumen LPJ Keuangan</a>
                    @endcan
                @else
                    <p>Referensi arsip SIMPRAM {{ $finance['code'] }}.</p>
                @endif
            @elseif ($compactView ?? false)
                @can('gudep.finance.view')
                    <a href="{{ route('finance.lpj', ['report' => $finance['id']]) }}">Buka LPJ Keuangan</a>
                @endcan
            @endif
        @elseif ($finance['exception'] ?? null)
            <p>Pengecualian keuangan — {{ $finance['exception'] }}</p>
        @else
            <p>Belum ada referensi LPJ Keuangan pada versi laporan ini.</p>
        @endif
        @break
    @case('attachments')
        @if (!empty($data['related_reports']))
            <p>Referensi laporan subkegiatan</p>
            <ul>
                @foreach ($data['related_reports'] as $related)
                    <li>{{ $related['kind'] }} · versi {{ $related['version'] }} · {{ $related['code'] ?? 'Referensi #'.$related['id'] }}</li>
                @endforeach
            </ul>
        @endif
        @if (!empty($data['attachments']['documents']))
            <p>Dokumen terbit terkait</p>
            <ul>
                @foreach ($data['attachments']['documents'] as $document)
                    <li>{{ $document['title'] }} · {{ $document['code'] }}</li>
                @endforeach
            </ul>
        @endif
        @if ($data['attachments']['activity_files'] || $data['attachments']['journal_files'])
            <ul>
                @foreach ($data['attachments']['activity_files'] as $file)
                    <li>Kegiatan · {{ $file }}</li>
                @endforeach
                @foreach ($data['attachments']['journal_files'] as $file)
                    <li>Jurnal ·
                        @if (($compactView ?? false) && auth()->user()?->can('journals.view'))
                            <a href="{{ route('journals.attachments.show', $file['id']) }}">{{ $file['original_name'] }}</a>
                        @else
                            {{ $file['original_name'] }}
                        @endif
                    </li>
                @endforeach
            </ul>
        @else
            <p>Belum ada lampiran pada sumber kegiatan dan jurnal.</p>
        @endif
        @break
@endswitch
