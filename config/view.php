<?php

$releaseCompiledViews = base_path('bootstrap/cache/views');

return [
    'paths' => [resource_path('views')],

    // The deploy script creates this directory only inside an extracted release.
    'compiled' => is_dir($releaseCompiledViews)
        ? $releaseCompiledViews
        : env('VIEW_COMPILED_PATH', realpath(storage_path('framework/views'))),
];
