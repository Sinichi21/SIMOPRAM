<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">

    <title>
        Rekap Nilai Ekstrakurikuler Pramuka
    </title>

    <style>
        @page { margin: 11mm 10mm {{ isset($verification) ? '24mm' : '12mm' }}; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 8pt; line-height: 1.23; color: #17201b; }
        .letterhead { position: relative; min-height: 18mm; padding: 0 23mm 2mm; margin-bottom: 3mm; border-bottom: 2pt double #17201b; text-align: center; }
        .letterhead-logo-left, .letterhead-logo-right { position: absolute; top: 0; height: 16mm; max-width: 20mm; }
        .letterhead-logo-left { left: 1mm; }
        .letterhead-logo-right { right: 1mm; }
        .letterhead-title { font-size: 14pt !important; font-weight: bold; line-height: 1.12; }
        .letterhead-address { font-size: 8pt; margin-top: 1mm; }
        .report-title { text-align: center; margin-bottom: 3mm; }
        .report-title h1 { font-size: 13pt; margin: 0; text-transform: uppercase; }
        .report-title p { font-size: 8.5pt; margin: .6mm 0 0; }
        .report-meta, .grade-table, .signature-table { width: 100%; border-collapse: collapse; }
        .report-meta { margin-bottom: 2.5mm; }
        .report-meta td { width: 50%; vertical-align: top; }
        .align-right { text-align: right; }
        .snapshot-box { margin-bottom: 3mm; padding: 1.5mm 2mm; border: .5pt solid #9daaa0; background: #f4f7f4; page-break-inside: avoid; }
        .checksum { font-family: "DejaVu Sans Mono", monospace; font-size: 7pt; overflow-wrap: break-word; }
        .continuation { page-break-before: always; }
        .section-label { margin: 1mm 0 1.5mm; font-weight: bold; page-break-after: avoid; }
        .grade-table { table-layout: fixed; font-size: 7.5pt; }
        .grade-table thead { display: table-header-group; }
        .grade-table tr { page-break-inside: avoid; }
        .grade-table th, .grade-table td { border: .55pt solid #9aa79e; padding: .9mm .75mm; vertical-align: middle; text-align: center; overflow-wrap: break-word; }
        .grade-table th { background: #e3ebe4; font-weight: bold; font-size: 7.2pt; line-height: 1.18; }
        .grade-table tbody tr:nth-child(even) { background: #f5f7f5; }
        .grade-table .weight { display: block; font-size: 6.8pt; font-weight: normal; margin-top: .5mm; }
        .grade-table .text-left { text-align: left; }
        .grade-table .description { text-align: left; vertical-align: top; white-space: pre-line; font-size: 7.2pt; }
        .grade-table .final-score { font-weight: bold; }
        .grade-table .empty { text-align: center; padding: 3mm; }
        .signature-table { margin-top: 5mm; page-break-inside: avoid; }
        .signature-table td { width: 50%; padding: 0 7mm; text-align: center; vertical-align: top; }
        .signature-space { height: 13mm; }
        .signature-name { font-weight: bold; text-decoration: underline; }
    </style>
</head>

<body>
@include('reports.pdf.partials.verification-footer')
@php
    $items = $selectedConfig?->items ?? collect();
    $widePaper = ($paper ?? 'a4') === 'a3';
    $longHeaders = $items->contains(fn ($item) => collect(preg_split('/\s+/u', $item->factor?->name ?? 'Faktor'))
        ->contains(fn ($word) => mb_strlen($word) > 9));
    $limit = $widePaper ? ($longHeaders ? 10 : 15) : ($longHeaders ? 6 : 10);
    $groupSize = (int) ceil(max(1, $items->count()) / max(1, ceil($items->count() / $limit)));
    $groups = $items->isEmpty() ? collect([collect()]) : $items->chunk($groupSize);
    $showNis = $showNis ?? true;
    $showClassroom = $showClassroom ?? true;
    $showDescription = $showDescription ?? true;
    $showWeights = $showWeights ?? true;
    $showSignatures = $showSignatures ?? true;

    $signatoryService = app(\App\Services\DocumentSignatoryService::class);

    $principal = $signatoryService->configured($documentSetting, 'principal', (int) $school->id);

    $responsible = $signatoryService->configured($documentSetting, 'responsible', (int) $school->id);

    $responsibleCoach = data_get($documentSetting, 'responsibleCoach');

    $principalName = $principal['name']
        ?? data_get($documentSetting, 'principal_name')
        ?? '........................';

    $principalIdentifier = $principal['identity']
        ?? (
            data_get($documentSetting, 'principal_nip')
                ? 'NIP. '.data_get($documentSetting, 'principal_nip')
                : ''
        );

    $principalPosition = $principal['position'] ?? 'Kepala Sekolah';

    $coachName = $responsible['name']
        ?? data_get($responsibleCoach, 'name')
        ?? '........................';

    $coachIdentifier = $responsible['identity']
        ?? (
            data_get($responsibleCoach, 'nip')
                ? 'NTA. '.data_get($responsibleCoach, 'nip')
                : ''
        );

    $responsiblePosition = $responsible['position'] ?? 'Pembina Pramuka';

    $signingCity = data_get($documentSetting, 'signing_city')
        ?? data_get($school, 'city')
        ?? 'Denpasar';

    $generatedAt =
        $reportGeneratedAt
        ?? now();
@endphp

@include('reports.pdf.lpj.partials.letterhead')

<div class="report-title">
    <h1>Rekapitulasi Nilai Kepramukaan</h1>
    <p>Semester {{ $semester?->name ?? '-' }} Tahun Ajaran {{ $academicYear?->name ?? '-' }}</p>
</div>

<table class="report-meta">
    <tr>
        <td>Kelas {{ $classroom?->name ?? 'Semua Kelas' }}</td>
        <td class="align-right">Sumber data {{ $reportSourceLabel ?? 'Data Berjalan' }}</td>
    </tr>
    <tr>
        <td>Dibuat {{ $generatedAt->format('d/m/Y H:i') }}</td>
        <td class="align-right">{{ isset($scopeLabel) ? $scopeLabel.' · ' : '' }}Jumlah peserta {{ number_format($students->count()) }} siswa</td>
    </tr>
</table>

@if (($reportSource ?? null) === 'snapshot' && $selectedClosure)
    <div class="snapshot-box">
        <strong>Snapshot Nilai Resmi v{{ $selectedClosure->version }}</strong>
        | Dikunci {{ $selectedClosure->locked_at?->format('d/m/Y H:i:s') ?? '-' }}
        | {{ number_format($selectedClosure->snapshot_count) }} siswa
        | Versi bobot kehadiran {{ $selectedClosure->attendance_source_version ?? '-' }}
        <div class="checksum">SHA-256 {{ $selectedClosure->snapshot_checksum ?? '-' }}</div>
    </div>
@endif

@foreach ($groups as $group)
    @php
        $widths = match (true) {
            $widePaper && ($items->count() > 10 || $longHeaders) => ['number' => 2.5, 'nis' => 5.5, 'name' => 16, 'classroom' => 4, 'final' => 5, 'grade' => 5, 'description' => 16],
            $longHeaders && $group->count() > 3 => ['number' => 3, 'nis' => 7, 'name' => 17, 'classroom' => 5, 'final' => 5, 'grade' => 5, 'description' => 18],
            default => ['number' => 3, 'nis' => 7, 'name' => 19, 'classroom' => 5, 'final' => 6, 'grade' => 6, 'description' => 20],
        };
        $componentBudget = 100 - array_sum($widths);
        $showSummary = $loop->last;
        $includeDescription = $showDescription && $showSummary;
        foreach (['nis' => $showNis, 'classroom' => $showClassroom, 'description' => $includeDescription,
            'final' => $showSummary, 'grade' => $showSummary] as $column => $visible) {
            if (! $visible) {
                if (! $showSummary && in_array($column, ['description', 'final', 'grade'], true)) {
                    $componentBudget += $widths[$column];
                } else {
                    $widths['name'] += $widths[$column];
                }
                unset($widths[$column]);
            }
        }
        $componentWidth = $group->isEmpty() ? 0 : min(12, $componentBudget / $group->count());
        $extra = $componentBudget - $componentWidth * $group->count();
        $widths['name'] += $includeDescription ? $extra * 0.45 : $extra;
        if ($includeDescription) {
            $widths['description'] += $extra * 0.55;
        }
        $columnCount = count($widths) + $group->count();
    @endphp
    @if ($groups->count() > 1)
        <div class="section-label {{ $loop->first ? '' : 'continuation' }}">
            Komponen {{ $loop->index * $groupSize + 1 }}-{{ $loop->index * $groupSize + $group->count() }} dari {{ $items->count() }}
        </div>
    @endif
    <table class="grade-table">
        <thead>
            <tr>
                <th style="width: {{ $widths['number'] }}%">No.</th>
                @if ($showNis)<th style="width: {{ $widths['nis'] }}%">NIS</th>@endif
                <th style="width: {{ $widths['name'] }}%">Nama Peserta Didik</th>
                @if ($showClassroom)<th style="width: {{ $widths['classroom'] }}%">Kelas</th>@endif
                @foreach ($group as $item)
                    <th style="width: {{ $componentWidth }}%">
                        {{ $item->factor?->name ?? 'Faktor '.$item->assessment_factor_id }}
                        @if ($showWeights)
                            <span class="weight">{{ rtrim(rtrim(number_format((float) $item->weight, 2, ',', '.'), '0'), ',') }}%</span>
                        @endif
                    </th>
                @endforeach
                @if ($showSummary)
                    <th style="width: {{ $widths['final'] }}%">Nilai Akhir</th>
                    <th style="width: {{ $widths['grade'] }}%">Predikat</th>
                @endif
                @if ($includeDescription)<th style="width: {{ $widths['description'] }}%">Deskripsi</th>@endif
            </tr>
        </thead>
        <tbody>
            @forelse ($students as $student)
                @php
                    $enrollment = $student->enrollments->first();
                    $studentScores = $scores->get($student->id, collect());
                    $final = $finalGrades->get($student->id);
                @endphp
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    @if ($showNis)<td>{{ $student->nis ?? '-' }}</td>@endif
                    <td class="text-left">{{ $student->name ?? '-' }}</td>
                    @if ($showClassroom)<td>{{ $enrollment?->classroom?->name ?? '-' }}</td>@endif
                    @foreach ($group as $item)
                        @php($score = $studentScores->get($item->assessment_factor_id)?->score)
                        <td>{{ $score !== null ? number_format((float) $score, 2, ',', '.') : '-' }}</td>
                    @endforeach
                    @if ($showSummary)
                        <td class="final-score">{{ $final?->final_score !== null ? number_format((float) $final->final_score, 2, ',', '.') : '-' }}</td>
                        <td>{{ $final?->letter_grade ?? '-' }}</td>
                    @endif
                    @if ($includeDescription)<td class="description">{{ $final?->description ?? '-' }}</td>@endif
                </tr>
            @empty
                <tr><td colspan="{{ $columnCount }}" class="empty">Tidak ada data siswa pada filter laporan yang dipilih.</td></tr>
            @endforelse
        </tbody>
    </table>
@endforeach

@if ($showSignatures)
<table class="signature-table">
    <tr>
        <td>
            Mengetahui,

            <br>

            {{ $principalPosition }}

            <div class="signature-space"></div>

            <div class="signature-name">
                {{ $principalName }}
            </div>

            @if ($principalIdentifier)
                <div>{{ $principalIdentifier }}</div>
            @endif
        </td>

        <td>
            {{ $signingCity }},
            {{ $generatedAt?->translatedFormat('d F Y') ?? '-' }}

            <br>

            {{ $responsiblePosition }}

            <div class="signature-space"></div>

            <div class="signature-name">
                {{ $coachName }}
            </div>

            @if ($coachIdentifier)
                <div>{{ $coachIdentifier }}</div>
            @endif
        </td>
    </tr>
</table>

@endif
</body>
</html>
