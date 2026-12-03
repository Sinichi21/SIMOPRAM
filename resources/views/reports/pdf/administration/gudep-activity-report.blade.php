<h1 style="text-align:center;font-size:15pt">Laporan Pertanggungjawaban Kegiatan</h1>
<p style="text-align:center;font-size:12pt">{{ $snapshot['data']['identity']['title'] }}<br>{{ $snapshot['data']['identity']['gudep'] }} · Versi {{ $report->version }}</p>
@foreach ($snapshot['sections'] as $section)
    @if ($section['status'] === 'not_applicable' || ($section['source'] === 'attachments' && $format !== 'attachments'))
        @continue
    @endif
    @if ($format === 'summary' && !$section['required'])
        @continue
    @endif
    @if (!$section['source'] && !$section['narrative'])
        @continue
    @endif
    @if ($section['source'] === 'approval')
        <div style="page-break-inside:avoid">
            <h2 style="font-size:11pt">{{ $section['title'] }}</h2>
            @if ($report->approved_at)
                <p>Disahkan oleh {{ $snapshot['approver'] }} pada {{ $report->approved_at->timezone('Asia/Makassar')->format('d/m/Y H:i') }} WITA.</p>
            @else
                <p>Dalam penyusunan atau pemeriksaan.</p>
            @endif
            {!! \App\Services\RichText::html($section['narrative']) !!}
        </div>
    @else
        <div @if (in_array($section['source'], ['identity', 'finance'], true)) style="page-break-inside:avoid" @endif>
            <h2 style="font-size:11pt;page-break-after:avoid">{{ $section['title'] }}</h2>
            @include('reports.pdf.administration.partials.gudep-activity-source', [
                'source' => $section['source'], 'data' => $snapshot['data'], 'finance' => $snapshot['finance'], 'compactView' => $format === 'summary',
            ])
        </div>
        {!! \App\Services\RichText::html($section['narrative']) !!}
    @endif
@endforeach
