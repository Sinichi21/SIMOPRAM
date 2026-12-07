<?php

use Illuminate\Support\Facades\File;
use Illuminate\View\Compilers\BladeCompiler;

test('compiled Blade is published inside each release even when its cache directory is initially missing', function () {
    $originalBasePath = base_path();
    $originalBootstrapPath = app()->bootstrapPath();
    $configFile = config_path('view.php');
    $fixture = config('view.compiled').'/release-cache-fixture';

    try {
        foreach (['previous', 'candidate'] as $version) {
            $release = $fixture.'/'.$version;
            File::ensureDirectoryExists($release);
            File::put($release.'/.release-revision', str_repeat('a', 40));
            $source = $release.'/page.blade.php';
            File::put($source, "<p>{{ '{$version}' }}</p>");
            app()->setBasePath($release);
            app()->useBootstrapPath($release.'/bootstrap');

            $view = require $configFile;
            $compiler = new BladeCompiler(app('files'), $view['compiled']);
            $compiler->compile($source);

            expect(realpath(dirname($compiler->getCompiledPath($source))))->toBe(realpath($release.'/bootstrap/cache/views'));
            expect(File::get($compiler->getCompiledPath($source)))->toContain($version);
        }
    } finally {
        app()->setBasePath($originalBasePath);
        app()->useBootstrapPath($originalBootstrapPath);
        File::deleteDirectory($fixture);
    }
});
