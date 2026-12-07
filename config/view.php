<?php

$releaseCompiledViews = base_path('bootstrap/cache/views');

return [
    'paths' => [resource_path('views')],

    // A release keeps its own compiler path even if its directory goes missing.
    'compiled' => is_file(base_path('.release-revision'))
        ? $releaseCompiledViews
        : env('VIEW_COMPILED_PATH', storage_path('framework/views')),
];
