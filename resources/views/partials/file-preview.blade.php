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
                <h1 class="file-preview__name">{{ $filename }}</h1>
            </div>
            <a href="{{ $downloadUrl }}" class="file-preview__download rounded-lg bg-emerald-800 px-4">Unduh berkas</a>
        </header>
        <div class="file-preview__content">
            @if ($previewTable !== null)
                <p class="file-preview__note">
                    @if ($previewTable['sheet'] !== null)
                        Lembar pertama: {{ $previewTable['sheet'] }}.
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
    </main>
</body>
</html>
