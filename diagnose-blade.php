<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';

$app->make(
    Kernel::class
)->bootstrap();

$compiler = $app->make('blade.compiler');

$files = File::allFiles(
    resource_path('views')
);

$passed = 0;
$failed = 0;

foreach ($files as $file) {
    $path = $file->getPathname();

    if (! str_ends_with($path, '.blade.php')) {
        continue;
    }

    try {
        $compiler->compile($path);
        echo "[PASS] {$path}".PHP_EOL;
        $passed++;
    } catch (Throwable $e) {
        echo PHP_EOL;
        echo "[FAIL] {$path}".PHP_EOL;
        echo "Error: {$e->getMessage()}".PHP_EOL;
        echo "Line: {$e->getLine()}".PHP_EOL;
        echo "Size: {$file->getSize()} bytes".PHP_EOL;
        echo str_repeat('-', 70).PHP_EOL;
        $failed++;
    }
}

echo PHP_EOL;
echo "Passed: {$passed}".PHP_EOL;
echo "Failed: {$failed}".PHP_EOL;

exit($failed > 0 ? 1 : 0);
