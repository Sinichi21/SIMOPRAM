<?php

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

function queueHeartbeat(int $expectedPid): int
{
    $started = hrtime(true);
    $releasePath = realpath(base_path());
    $connection = config('queue.default');
    $queue = config("queue.connections.{$connection}.queue");
    $driver = config("queue.connections.{$connection}.driver");
    $correlationId = bin2hex(random_bytes(16));
    $key = 'deploy-heartbeat:'.$correlationId;
    $diagnostic = [
        'correlation_id' => $correlationId,
        'expected_release_id' => $releasePath === false ? null : basename($releasePath),
        'expected_commit_sha' => $releasePath === false ? null : trim((string) @file_get_contents($releasePath.'/.release-revision')),
        'expected_worker_pid' => $expectedPid,
        'queue_connection' => $connection,
        'queue_name' => $queue,
        'redis_cache_connection' => config('cache.stores.redis.connection'),
    ];
    $finish = static function (string $status) use (&$diagnostic, $started): int {
        $diagnostic['status'] = $status;
        $diagnostic['duration_ms'] = (int) ((hrtime(true) - $started) / 1_000_000);
        fwrite(STDERR, 'Queue heartbeat '.json_encode($diagnostic, JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL);

        return $status === 'ok' ? 0 : 1;
    };

    if ($expectedPid < 1 || ! $releasePath
        || ! preg_match('/^[a-f0-9]{40}$/D', $diagnostic['expected_commit_sha'])) {
        return $finish('invalid_release_or_worker_identity');
    }
    if (! in_array($driver, ['redis', 'database'], true) || ! is_string($queue) || $queue === ''
        || config("queue.connections.{$connection}.retry_after") <= 60
        || config('cache.stores.redis.driver') !== 'redis') {
        return $finish('invalid_queue_or_cache_configuration');
    }

    try {
        $cache = Cache::store('redis');
        $cache->get($key);
    } catch (Throwable) {
        return $finish('redis_cache_read_failed');
    }

    // A receipt independent of Redis distinguishes a missing cache response from an unobserved job.
    $receipt = $releasePath.'/bootstrap/cache/.deploy-heartbeat-'.$correlationId;
    $file = @fopen($receipt, 'xb');
    if ($file === false) {
        return $finish('receipt_create_failed');
    }
    fclose($file);

    try {
        if (! chmod($receipt, 0660)) {
            return $finish('receipt_permission_failed');
        }

        $diagnostic['dispatched_at'] = gmdate(DATE_ATOM);
        $expiresAt = time() + 120;
        try {
            $job = CallQueuedClosure::create(static function () use ($key, $receipt, $expiresAt): void {
                if (time() >= $expiresAt) {
                    return;
                }
                $stream = @fopen($receipt, 'r+b');
                if ($stream === false) {
                    return;
                }

                try {
                    $workerPath = realpath(base_path());
                    $revision = $workerPath === false ? '' : trim((string) @file_get_contents($workerPath.'/.release-revision'));
                    $cacheConnection = config('cache.stores.redis.connection');
                    $response = [
                        'actual_release_id' => $workerPath === false ? null : basename($workerPath),
                        'actual_commit_sha' => preg_match('/^[a-f0-9]{40}$/D', $revision) ? $revision : null,
                        'actual_worker_pid' => getmypid(),
                        'worker_received_at' => gmdate(DATE_ATOM),
                        'worker_redis_cache_connection' => $cacheConnection,
                        'worker_redis_cache_db' => config("database.redis.{$cacheConnection}.database"),
                        'worker_cache_prefix_hash' => hash('sha256', (string) config('cache.prefix')),
                        'worker_redis_prefix_hash' => hash('sha256', (string) config('database.redis.options.prefix')),
                    ];
                    $directory = @opendir(storage_path('app/private/temporary-file-reviews'));
                    $response['worker_preview_access'] = $directory !== false
                        && is_writable(storage_path('app/private/temporary-file-reviews'));
                    if ($directory !== false) {
                        closedir($directory);
                    }
                    fwrite($stream, json_encode($response, JSON_THROW_ON_ERROR).PHP_EOL);

                    try {
                        $response['cache_written'] = Cache::store('redis')->put($key, $response, 120);
                    } catch (Throwable) {
                        $response['cache_written'] = false;
                    }

                    fwrite($stream, json_encode($response, JSON_THROW_ON_ERROR).PHP_EOL);
                } finally {
                    fclose($stream);
                }
            })->onConnection($connection)->onQueue($queue);

            app(Dispatcher::class)->dispatch($job);
        } catch (Throwable) {
            return $finish($driver === 'redis' ? 'redis_queue_dispatch_failed' : 'database_queue_dispatch_failed');
        }

        $cacheConnection = $diagnostic['redis_cache_connection'];
        $diagnostic['redis_cache_db'] = config("database.redis.{$cacheConnection}.database");
        $diagnostic['cache_prefix_hash'] = hash('sha256', (string) config('cache.prefix'));
        $diagnostic['redis_prefix_hash'] = hash('sha256', (string) config('database.redis.options.prefix'));
        $deadline = hrtime(true) + 45_000_000_000;
        $observed = false;
        do {
            $records = file($receipt, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $response = json_decode($records ? end($records) : '', true);
            if (is_array($response) && array_key_exists('cache_written', $response)) {
                $diagnostic += $response;
                $diagnostic['received_at'] = gmdate(DATE_ATOM);
                if ($response['actual_release_id'] !== $diagnostic['expected_release_id']
                    || $response['actual_commit_sha'] !== $diagnostic['expected_commit_sha']) {
                    return $finish('wrong_release');
                }
                if ($response['actual_worker_pid'] !== $expectedPid) {
                    return $finish('wrong_worker');
                }
                if (! $response['cache_written']) {
                    return $finish('redis_cache_write_failed');
                }
                try {
                    $cached = $cache->get($key);
                } catch (Throwable) {
                    return $finish('redis_cache_read_failed');
                }
                unset($response['cache_written']);
                if ($cached !== $response) {
                    return $finish($cached === null ? 'cache_response_missing' : 'cache_response_mismatch');
                }
                if (! $response['worker_preview_access']) {
                    return $finish('worker_preview_storage_denied');
                }

                return $finish('ok');
            }
            if (is_array($response)) {
                $observed = true;
                $diagnostic += $response;
            }
            usleep(250_000);
        } while (hrtime(true) < $deadline);

        $diagnostic['execution_observed'] = $observed;

        return $finish($observed ? 'worker_response_timeout' : 'queue_timeout');
    } finally {
        unlink($receipt);
        try {
            $cache->forget($key);
        } catch (Throwable) {
            // The probe key has a TTL even if Redis is unavailable during cleanup.
        }
    }
}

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
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", timeout: 5);
            if ($socket === false) {
                fwrite(STDERR, "Reverb readiness: connection_unavailable\n");
                exit(1);
            }
            stream_set_timeout($socket, 5);
            fwrite($socket, "GET /app/{$appKey}?protocol=7 HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nOrigin: {$origin}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: {$key}\r\n\r\n");
            $status = fgets($socket);
            while (($line = fgets($socket)) !== false && $line !== "\r\n") {
                // Drain the upgrade headers before reading the WebSocket frame.
            }
            $frame = fread($socket, 2);
            if (! str_starts_with((string) $status, 'HTTP/1.1 101 ') || strlen($frame) !== 2) {
                fwrite(STDERR, "Reverb readiness: websocket_upgrade_failed\n");
                exit(1);
            }
            $size = ord($frame[1]) & 127;
            if ($size === 126) {
                $length = stream_get_contents($socket, 2);
                $size = strlen($length) === 2 ? unpack('n', $length)[1] : 0;
            }
            if ($size < 1 || $size > 4096 || ! str_contains(stream_get_contents($socket, $size), 'pusher:connection_established')) {
                fwrite(STDERR, "Reverb readiness: pusher_handshake_failed\n");
                exit(1);
            }
            fclose($socket);
            exit(0);
        }

        $stage = 'queue heartbeat';
        exit(queueHeartbeat((int) ($argv[2] ?? 0)));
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
