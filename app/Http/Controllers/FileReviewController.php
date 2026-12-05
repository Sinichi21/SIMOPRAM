<?php

namespace App\Http\Controllers;

use App\Models\ReportVerification;
use App\Services\FilePreviewContent;
use App\Services\FilePreviewStorage;
use App\Services\ReportVerificationService;
use App\Support\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class FileReviewController extends Controller
{
    public function __invoke(Request $request, string $id, string $mode, FilePreviewStorage $storage, FilePreviewContent $content): Response
    {
        $file = $storage->authorize($request, $id);
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        $archive = $file['archive'] ? ReportVerification::query()->where('school_id', app(SchoolContext::class)->id())
            ->where('code', $file['archive'])->firstOrFail() : null;
        abort_if($archive?->isRevoked(), 409, 'Dokumen telah dicabut.');
        $native = in_array($file['mime'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true);
        if ($mode === 'download' || $mode === 'inline') {
            abort_if($mode === 'inline' && ! $native, 404);
            $disposition = $mode === 'inline' ? 'inline' : 'attachment';
            if ($archive) {
                $registry = app(ReportVerificationService::class);
                $bytes = $registry->archivedPdfBinary($archive);
                if ($mode === 'download') {
                    $registry->recordRedownload($archive);
                }

                return response($bytes, 200, $headers + [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $file['filename'], str_replace('%', '', Str::ascii($file['filename']))),
                ]);
            }

            return response()->download($file['path'], $file['filename'], $headers + ['Content-Type' => $file['mime']], $disposition);
        }

        $size = $archive ? $archive->file_size : filesize($file['path']);
        $preview = ! $native && $size <= 15 * 1024 * 1024
            ? $content->content(file_get_contents($file['path']), $file['filename'], $request->query('sheet')) : null;
        if ($file['mime'] === 'text/plain' && $preview === null && $size <= 200000) {
            $preview = mb_scrub(file_get_contents($file['path']), 'UTF-8');
        }
        $metadata = $file['metadata'];
        if ($school = app(SchoolContext::class)->school()) {
            $metadata['Sekolah'] ??= $school->name;
        }

        return response()->view('partials.file-preview', [
            'filename' => $file['filename'],
            'title' => $file['title'],
            'metadata' => $metadata,
            'generatedAt' => now('Asia/Makassar')->setTimestamp($archive?->issued_at?->timestamp ?? $file['generated'])->format('d/m/Y H:i').' WITA',
            'size' => $size,
            'extension' => strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION)),
            'downloadUrl' => $storage->url($id, 'download', $file['expires']),
            'inlineUrl' => $native ? $storage->url($id, 'inline', $file['expires']) : null,
            'printable' => $file['mime'] === 'application/pdf',
            'sheets' => collect($preview['sheets'] ?? [])->mapWithKeys(fn (string $sheet): array => [
                $sheet => $storage->url($id, 'review', $file['expires'], $sheet),
            ]),
            'previewTable' => is_array($preview) ? $preview : null,
            'previewText' => is_string($preview) ? $preview : null,
        ], headers: $headers);
    }
}
