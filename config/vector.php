<?php

return [
    'python' => env('VECTOR_PYTHON', PHP_OS_FAMILY === 'Windows'
        ? storage_path('framework/testing-vector-env/Scripts/python.exe') : 'python3'),
    'runner_users' => array_filter(array_map('intval', explode(',', env('VECTOR_RUNNER_USER_IDS', '')))),
    'models' => [
        'openai/gpt-6.3-astra' => 'GPT-6.3 Astra',
        'openai/gpt-6.2-sol' => 'GPT-6.2 Sol',
        'openai/gpt-6.2-astra' => 'GPT-6.2 Astra',
        'openai/gpt-6.1-sol' => 'GPT-6.1 Sol',
    ],
];
