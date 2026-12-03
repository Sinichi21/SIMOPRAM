<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Pratinjau laporan</title>
    <style>
        @page { margin: 20mm 17mm; }
        body { font: 10pt "DejaVu Sans", sans-serif; color: #18181b; }
    </style>
</head>
<body>
    @include('administration.partials.gudep-document-letterhead', [
        'letterhead' => \App\Support\GudepDocumentLetterhead::resolve($gudep->school, $gudep, 'mabigus'),
    ])
    <p style="text-align:center;font-weight:bold">PRATINJAU</p>
    @include($contentView, $contentData)
</body>
</html>
