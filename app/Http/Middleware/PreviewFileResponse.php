<?php

namespace App\Http\Middleware;

use App\Services\FilePreviewContent;
use App\Services\FilePreviewStorage;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class PreviewFileResponse
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response->isSuccessful() || $request->boolean('download') || $request->routeIs('file-review.show')
            || $request->is('api/*') || $response->headers->get('X-File-Preview') === 'bypass') {
            return $response;
        }
        if ($request->hasHeader('X-Livewire') && $response instanceof JsonResponse) {
            $data = $response->getData(true);
            $changed = false;
            foreach ($data['components'] ?? [] as $index => $component) {
                if (isset($component['effects']['download'])) {
                    $file = $component['effects']['download'];
                    $binary = base64_decode($file['content'], true);
                    if ($binary === false) {
                        continue;
                    }
                    $params = $this->livewirePreview($request, $file, $binary);
                    $componentId = json_decode($component['snapshot'] ?? '{}', true)['memo']['id'] ?? null;
                    if ($componentId !== null) {
                        $params['componentId'] = $componentId;
                    }
                    $data['components'][$index]['effects']['dispatches'][] = [
                        'name' => 'file-preview', 'params' => $params,
                    ];
                    unset($data['components'][$index]['effects']['download']);
                    $changed = true;
                }
            }
            if ($changed) {
                $response->setData($data);
                $response->headers->remove('Content-Length');
            }

            return $response;
        }
        $disposition = $response->headers->get('Content-Disposition');
        if (! $disposition || ! in_array($request->method(), ['GET', 'POST'], true)) {
            return $response;
        }
        $mime = strtolower(explode(';', $response->headers->get('Content-Type', ''))[0]);
        preg_match('/filename=(?:"([^"]+)"|([^;\\s]+))/i', $disposition, $matches);
        $filename = ($matches[1] ?? '') ?: ($matches[2] ?? 'Berkas');
        if (preg_match("/filename\\*=utf-8''([^;]+)/i", $disposition, $encodedName)) {
            $filename = rawurldecode($encodedName[1]);
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $native = in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)
            || ($mime === 'text/plain' && ! in_array($extension, ['csv', 'xml'], true));
        if ($request->hasSession() && $request->user() && ($request->boolean('review') || ! $native || $request->isMethod('POST'))) {
            $review = app(FilePreviewStorage::class)->reviewResponse($request, $response, $filename, $mime ?: 'application/octet-stream');

            return $this->preserveCookies($response, $review);
        }
        if ($request->isMethod('POST') || $request->query('signature')) {
            return $response;
        }
        if ($native) {
            $response->headers->set('Content-Disposition', preg_replace('/^attachment/i', 'inline', $disposition));
            $response->headers->set('X-Content-Type-Options', 'nosniff');

            return $response;
        }
        $preview = null;
        if ($response instanceof BinaryFileResponse && $response->getFile()->getSize() <= 15 * 1024 * 1024) {
            $preview = app(FilePreviewContent::class)->content(file_get_contents($response->getFile()->getPathname()), $filename);
        }

        $review = response()->view('partials.file-preview', [
            'downloadUrl' => $request->fullUrlWithQuery(['download' => 1]),
            'filename' => $filename,
            'extension' => $extension,
            'previewText' => is_string($preview) ? $preview : null,
            'previewTable' => is_array($preview) ? $preview : null,
        ])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);

        return $this->preserveCookies($response, $review);
    }

    private function preserveCookies(Response $original, Response $review): Response
    {
        foreach ($original->headers->getCookies() as $cookie) {
            $review->headers->setCookie($cookie);
        }

        return $review;
    }

    private function livewirePreview(Request $request, array $file, string $binary): array
    {
        if ($request->hasSession() && $request->user()) {
            $mime = strtolower(explode(';', $file['contentType'] ?? 'application/octet-stream')[0]);
            $metadata = $request->attributes->get('file-preview.exports', [])[$file['name']] ?? [];
            foreach ($metadata as $attribute => $value) {
                $request->attributes->set('file-preview.'.$attribute, $value);
            }
            try {
                return [
                    'name' => $file['name'],
                    'reviewUrl' => app(FilePreviewStorage::class)->store($request, $file['name'], $mime, $binary),
                ];
            } catch (Throwable $exception) {
                report($exception);
            } finally {
                foreach ($metadata as $attribute => $value) {
                    $request->attributes->remove('file-preview.'.$attribute);
                }
            }
        }

        $preview = app(FilePreviewContent::class)->content($binary, $file['name']);

        return $file + [
            'previewText' => is_string($preview) ? $preview : null,
            'previewTable' => is_array($preview) ? $preview : null,
        ];
    }
}
