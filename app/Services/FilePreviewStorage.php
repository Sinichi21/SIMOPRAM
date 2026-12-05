<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class FilePreviewStorage
{
    private const DIRECTORY = 'temporary-file-reviews';

    public function store(Request $request, string $filename, string $mime, mixed $contents): string
    {
        $id = Str::uuid()->toString();
        $directory = self::DIRECTORY.'/'.$id;
        $expires = now()->addMinutes(30);
        $disk = Storage::disk('local');
        $manifest = [
            'filename' => $filename,
            'mime' => $mime,
            'title' => $request->attributes->get('file-preview.title', $filename),
            'metadata' => $request->attributes->get('file-preview.metadata', []),
            'permission' => $request->attributes->get('file-preview.permission'),
            'archive' => $request->attributes->get('file-preview.archive'),
            'user' => $request->user()->getAuthIdentifier(),
            'session' => hash('sha256', $request->session()->getId()),
            'school' => $request->session()->get('active_school_id'),
            'generated' => now()->timestamp,
            'expires' => $expires->timestamp,
        ];

        try {
            if ((! $manifest['archive'] && ! $disk->put($directory.'/file', $contents))
                || ! $disk->put($directory.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('Penyimpanan sementara untuk pratinjau berkas tidak tersedia.');
            }
        } catch (Throwable $exception) {
            $disk->deleteDirectory($directory);

            throw $exception;
        }

        return $this->url($id, 'review', $expires->timestamp);
    }

    public function reviewResponse(Request $request, Response $response, string $filename, string $mime): Response
    {
        if ($request->attributes->has('file-preview.archive')) {
            try {
                return redirect()->to($this->store($request, $filename, $mime, null), 303, ['Cache-Control' => 'private, no-store']);
            } catch (Throwable $exception) {
                report($exception);

                return $response;
            }
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            return $response;
        }
        ob_start(static function (string $chunk) use ($stream): string {
            if (fwrite($stream, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('Berkas belum dapat ditulis secara lengkap.');
            }

            return '';
        }, 65536);

        try {
            try {
                $response->sendContent();
            } finally {
                ob_end_flush();
            }
        } catch (Throwable $exception) {
            fclose($stream);

            throw $exception;
        }

        rewind($stream);
        try {
            $url = $this->store($request, $filename, $mime, $stream);
            fclose($stream);

            return redirect()->to($url, 303, ['Cache-Control' => 'private, no-store']);
        } catch (Throwable $exception) {
            report($exception);
            rewind($stream);

            return response()->streamDownload(function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            }, $filename, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store']);
        }
    }

    public function authorize(Request $request, string $id): array
    {
        $directory = self::DIRECTORY.'/'.$id;
        $disk = Storage::disk('local');
        abort_unless($disk->exists($directory.'/manifest.json'), 404);
        $manifest = $disk->json($directory.'/manifest.json');
        abort_unless(is_array($manifest) && $manifest['expires'] >= now()->timestamp
            && $manifest['user'] === $request->user()->getAuthIdentifier()
            && hash_equals($manifest['session'], hash('sha256', $request->session()->getId()))
            && $manifest['school'] === $request->session()->get('active_school_id'), 404);
        abort_if($manifest['permission'] && ! $request->user()->can($manifest['permission']), 403);
        abort_unless($manifest['archive'] || $disk->exists($directory.'/file'), 404);

        return $manifest + ['path' => $disk->path($directory.'/file')];
    }

    public function url(string $id, string $mode, int $expires, ?string $sheet = null): string
    {
        return URL::temporarySignedRoute('file-review.show', now()->setTimestamp($expires), array_filter([
            'id' => $id, 'mode' => $mode, 'sheet' => $sheet,
        ], fn ($value): bool => $value !== null));
    }

    public function prune(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->directories(self::DIRECTORY) as $directory) {
            if (filemtime($disk->path($directory)) < now()->subHour()->timestamp) {
                $disk->deleteDirectory($directory);
            }
        }
    }
}
