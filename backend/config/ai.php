<?php

return [
    'pool' => [
        'staff_per_key' => (int) env('AI_STAFF_PER_KEY', 20),
        'client_per_key' => (int) env('AI_CLIENT_PER_KEY', 7),
        'staff_global' => (int) env('AI_STAFF_GLOBAL', 20),
        'client_global' => (int) env('AI_CLIENT_GLOBAL', 20),
        'default_per_key' => (int) env('AI_DEFAULT_PER_KEY', 3),
        'default_global' => (int) env('AI_DEFAULT_GLOBAL', 40),
        'wait_seconds' => (int) env('AI_POOL_WAIT_SECONDS', 15),
    ],
];
