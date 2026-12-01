<?php

return [
    'mode' => env('NOTIFICATION_MODE', 'polling'),
    'poll_interval' => (int) env('NOTIFICATION_POLL_INTERVAL', 30),
];
