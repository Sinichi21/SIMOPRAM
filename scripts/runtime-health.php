<?php

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

if (PHP_SAPI !== 'cli' && ($_SERVER['SIMOPRAM_INTERNAL_PROBE'] ?? '') !== '1') {
    http_response_code(404);
    exit;
}

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$stage = 'boot';

try {
    $app->make(ConsoleKernel::class)->bootstrap();
    $release = basename($app->basePath());

    if (PHP_SAPI === 'cli') {
        if (($argv[1] ?? '') === 'reverb') {
            $stage = 'Reverb WebSocket';
            $port = (int) config('reverb.servers.reverb.port');
            $appKey = rawurlencode((string) config('reverb.apps.apps.0.key'));
            $origin = config('app.url');
            $key = base64_encode(random_bytes(16));
            $socket = stream_socket_client("tcp://127.0.0.1:{$port}", timeout: 5);
            if ($socket === false) {
                throw new RuntimeException('Reverb is unavailable');
            }
            stream_set_timeout($socket, 5);
            fwrite($socket, "GET /app/{$appKey}?protocol=7 HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nOrigin: {$origin}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: {$key}\r\n\r\n");
            $status = fgets($socket);
            while (($line = fgets($socket)) !== false && $line !== "\r\n") {
                // Drain the upgrade headers before reading the WebSocket frame.
            }
            $frame = fread($socket, 2);
            if (! str_starts_with((string) $status, 'HTTP/1.1 101 ') || strlen($frame) !== 2) {
                throw new RuntimeException('Reverb did not upgrade the connection');
            }
            $size = ord($frame[1]) & 127;
            if ($size === 126) {
                $size = unpack('n', stream_get_contents($socket, 2))[1];
            }
            if ($size < 1 || $size > 4096 || ! str_contains(stream_get_contents($socket, $size), 'pusher:connection_established')) {
                throw new RuntimeException('Reverb did not establish a Pusher connection');
            }
            fclose($socket);
            exit(0);
        }

        $stage = 'queue heartbeat';
        $connection = config('queue.default');
        if (! in_array(config("queue.connections.{$connection}.driver"), ['redis', 'database'], true)
            || config("queue.connections.{$connection}.retry_after") <= 60) {
            throw new RuntimeException('Expected a persistent queue with retry_after longer than the worker timeout');
        }
        $key = 'deploy-heartbeat:'.bin2hex(random_bytes(16));
        dispatch(static function () use ($key): void {
            Cache::store('redis')->put($key, basename(base_path()), 120);
        });
        for ($attempt = 0; $attempt < 45; $attempt++) {
            if (Cache::store('redis')->pull($key) === $release) {
                exit(0);
            }
            sleep(1);
        }
        throw new RuntimeException('Queue heartbeat timed out');
    }

    $stage = 'database';
    DB::select('select 1');
    $stage = 'redis';
    Redis::connection()->ping();

    $stage = 'runtime paths';
    $compiled = config('view.compiled');
    if ($compiled !== $app->bootstrapPath('cache/views') || config('app.debug') || ! config('app.key')) {
        throw new RuntimeException('Invalid runtime configuration');
    }
    foreach ([$compiled, $compiled.'/livewire', storage_path('app/private'), storage_path('app/public')] as $directory) {
        $temporary = @tempnam($directory, '.deploy-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create runtime file');
        }
        try {
            if (dirname($temporary) !== realpath($directory) || ! rename($temporary, $temporary.'.ready')) {
                throw new RuntimeException('Cannot publish runtime file');
            }
            $temporary .= '.ready';
        } finally {
            unlink($temporary);
        }
    }

    $stage = 'DomPDF runtime';
    $pdf = Pdf::loadHTML('<p style="font-family: DejaVu Sans">SIMPRAM PDF — Pramuka</p>');
    $options = $pdf->getDomPDF()->getOptions();
    $fonts = realpath(storage_path('fonts'));
    if ($fonts === false || realpath($options->getFontDir()) !== $fonts || realpath($options->getFontCache()) !== $fonts
        || ! is_file($pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans').'.ttf')) {
        throw new RuntimeException('DomPDF shared font directory or bundled font is unavailable');
    }
    foreach ([$options->getFontCache(), $options->getTempDir()] as $directory) {
        $temporary = @tempnam($directory, '.dompdf-');
        if ($temporary === false) {
            throw new RuntimeException('DomPDF runtime path is not writable');
        }
        try {
            if (dirname($temporary) !== realpath($directory) || file_put_contents($temporary, 'SIMPRAM PDF') === false) {
                throw new RuntimeException('Cannot write to the configured DomPDF runtime path');
            }
        } finally {
            unlink($temporary);
        }
    }
    if (! str_starts_with($pdf->output(), '%PDF-')) {
        throw new RuntimeException('DomPDF did not produce a valid PDF header');
    }

    $stage = 'dashboard account';
    $user = User::query()->find((int) config('deployment.smoke_user_id'));
    if (! $user?->is_active || $user->isSystemAdmin()
        || $user->last_active_school_id || $user->schoolMemberships()->exists()) {
        throw new RuntimeException('Expected an active dedicated account without tenant access');
    }
    Auth::guard('web')->setUser($user);

    $stage = 'dashboard render';
    $request = Request::create(rtrim(config('app.url'), '/').'/dashboard');
    $dashboard = $app->make(HttpKernel::class)->handle($request);
    if ($dashboard->getStatusCode() !== 200
        || ! str_contains($dashboard->getContent(), 'wire:snapshot')
        || ! str_contains($dashboard->getContent(), 'simpram-app')) {
        throw new RuntimeException('Authenticated dashboard or shared navigation failed');
    }

    header('Content-Type: text/plain');
    header('Cache-Control: no-store');
    header('X-Simopram-PDF: rendered');
    echo $release;
} catch (Throwable $exception) {
    error_log("SIMOPRAM deploy probe failed at {$stage}: ".$exception::class);
    if (PHP_SAPI !== 'cli') {
        http_response_code(503);
    }
    echo "Deploy probe failed at {$stage}\n";
    exit(1);
}
