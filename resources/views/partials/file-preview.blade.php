<!DOCTYPE html>
<html lang="id">
<head>
    @include('partials.head', ['title' => $filename.' · Pratinjau berkas'])
</head>
<body class="file-preview simpram-app app-content min-h-screen bg-[#f7f5ee] text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
    <main class="file-preview__card">
        <header class="file-preview__header app-page-heading">
            <div class="file-preview__heading">
                <span class="file-preview__format rounded-full">{{ $extension !== '' ? strtoupper($extension) : 'Berkas' }}</span>
                <h1 class="file-preview__name">{{ $title ?? $filename }}</h1>
                @if (isset($title) && $title !== $filename)
                    <p class="mt-1 break-all text-sm text-zinc-600 dark:text-zinc-300">{{ $filename }}</p>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-3">
                @if ($printable ?? false)
                    <a href="{{ $inlineUrl }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border px-4 py-2 text-sm">Buka PDF untuk cetak</a>
                @endif
                <a href="{{ $downloadUrl }}" class="file-preview__download rounded-lg bg-emerald-800 px-4 py-2 text-sm">Unduh berkas</a>
            </div>
        </header>
        @if (isset($generatedAt))
            <dl class="mt-5 grid gap-4 border-y border-zinc-200 py-4 text-sm sm:grid-cols-2 dark:border-zinc-700">
                @foreach ($metadata + ['Dibuat' => $generatedAt, 'Ukuran berkas' => number_format($size / 1024, 1, ',', '.').' KB'] as $label => $value)
                    <div><dt class="text-zinc-600 dark:text-zinc-300">{{ $label }}</dt><dd class="mt-1 break-words font-semibold">{{ $value }}</dd></div>
                @endforeach
            </dl>
        @endif
        <div class="file-preview__content">
            @if (isset($inlineUrl))
                <iframe src="{{ $inlineUrl }}" title="Isi {{ $filename }}" class="h-[75vh] w-full rounded-md border-0"></iframe>
            @elseif ($previewTable !== null)
                @if (isset($sheets) && $sheets->count() > 1)
                    <nav aria-label="Lembar kerja" class="mb-3 flex flex-wrap gap-2">
                        @foreach ($sheets as $sheet => $url)
                            <a href="{{ $url }}" @if ($sheet === $previewTable['sheet']) aria-current="page" @endif
                                class="rounded-lg border px-3 py-1.5 text-sm aria-[current=page]:font-semibold">{{ $sheet }}</a>
                        @endforeach
                    </nav>
                @endif
                <p class="file-preview__note">
                    @if ($previewTable['sheet'] !== null)
                        Lembar {{ $previewTable['sheet'] }}.
                    @endif
                    Cuplikan hingga 200 baris dan 52 kolom. Unduh berkas untuk melihat isi lengkap.
                </p>
                <div class="file-preview__grid" role="region" tabindex="0" aria-label="Cuplikan tabel">
                    <table class="file-preview__table" aria-label="Isi berkas">
                        <tbody>
                            @foreach ($previewTable['rows'] as $row)
                                <tr>
                                    @foreach ($row as $cell)
                                        <td>{{ $cell }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @elseif ($previewText === null)
                <p class="file-preview__note">Pratinjau isi tidak tersedia. Unduh berkas untuk membukanya di aplikasi yang sesuai.</p>
            @else
                <p class="file-preview__note">Cuplikan isi berkas. Unduh berkas untuk melihat isi lengkap.</p>
                <pre class="file-preview__text" tabindex="0" aria-label="Cuplikan isi berkas">{{ $previewText }}</pre>
            @endif
        </div>
        @if (isset($generatedAt))
            <button type="button" x-data x-on:click="if (history.length > 1) history.back(); else window.close()"
                class="mt-4 rounded-lg border px-4 py-2 text-sm">Kembali atau tutup</button>
        @endif
    </main>
</body>
</html>
