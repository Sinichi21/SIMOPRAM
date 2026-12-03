<?php

namespace App\Console\Commands;

use Illuminate\Foundation\Console\ViewCacheCommand;
use Livewire\Features\SupportMorphAwareBladeCompilation\SupportMorphAwareBladeCompilation;
use Throwable;

class DiagnoseBladeViews extends ViewCacheCommand
{
    protected $signature = 'view:diagnose';

    protected $description = 'Compile each application and package Blade view and report any failing files';

    public function handle(): int
    {
        $compiler = $this->laravel['view']->getEngineResolver()->resolve('blade')->getCompiler();
        $passed = 0;
        $failed = 0;

        $this->line('PHP '.PHP_VERSION.' | PCRE '.PCRE_VERSION.' | JIT '.(ini_get('pcre.jit') ? 'on' : 'off'));

        // Use the framework's own path and extension discovery to match view:cache.
        foreach ($this->paths() as $path) {
            foreach ($this->bladeFilesIn([$path]) as $file) {
                $view = $file->getRealPath() ?: $file->getPathname();

                try {
                    $compiler->compile($view);
                    $passed++;
                } catch (Throwable $exception) {
                    $failed++;
                    $this->error('Blade compilation failed: '.$view);
                    $this->line($exception->getMessage());
                    $this->line($exception->getFile().':'.$exception->getLine());
                    $this->reportMorphPatternSize($exception);
                }
            }
        }

        $this->line("Blade files compiled: {$passed}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function reportMorphPatternSize(Throwable $exception): void
    {
        foreach ($exception->getTrace() as $frame) {
            if (($frame['class'] ?? null) === SupportMorphAwareBladeCompilation::class
                && $frame['function'] === 'replaceMatchIfNotInsideAHtmlTag'
                && isset($frame['args'][2], $frame['args'][3])) {
                $this->line(sprintf('Livewire pattern: %d bytes. Matched directive: %d bytes.',
                    strlen($frame['args'][2]), strlen($frame['args'][3])));

                return;
            }
        }
    }
}
