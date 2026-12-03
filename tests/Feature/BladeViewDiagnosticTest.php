<?php

use Illuminate\Support\Facades\File;
use Illuminate\View\FileViewFinder;

test('Blade diagnostics compile application and registered package views and report each failing file', function () {
    $fixtures = config('view.compiled').'/diagnostic-fixtures';
    $application = $fixtures.'/application';
    $package = $fixtures.'/package';
    File::ensureDirectoryExists($application);
    File::ensureDirectoryExists($package);
    File::put($application.'/working.blade.php', '<p>{{ $value }}</p>');
    File::put($application.'/broken-app.blade.php', 'fixture: broken application view');
    File::put($package.'/broken-package.blade.php', 'fixture: broken package view');

    $finder = new FileViewFinder(app('files'), [$application]);
    $finder->addNamespace('diagnostic-fixture', $package);
    app('view')->setFinder($finder);
    app('blade.compiler')->precompiler(function (string $source): string {
        if (str_starts_with($source, 'fixture: broken')) {
            throw new RuntimeException($source);
        }

        return $source;
    });

    $this->artisan('view:diagnose')
        ->expectsOutputToContain('broken-app.blade.php')
        ->expectsOutputToContain('broken-package.blade.php')
        ->expectsOutput('Blade files compiled: 1. Failed: 2.')
        ->assertFailed();
});
