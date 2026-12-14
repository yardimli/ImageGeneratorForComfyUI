<?php

return [
    'python' => env('VECTOR_PYTHON', PHP_OS_FAMILY === 'Windows'
        ? storage_path('framework/testing-vector-env/Scripts/python.exe') : 'python3'),
    'runner_users' => array_filter(array_map('intval', explode(',', env('VECTOR_RUNNER_USER_IDS', '')))),
];
