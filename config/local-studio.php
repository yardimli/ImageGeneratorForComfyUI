<?php

return [
    'enabled' => env('LOCAL_STUDIO_ENABLED', false),
    'group' => env('LOCAL_STUDIO_GROUP'),
    'hub' => env('LOCAL_STUDIO_HUB_URL', 'https://vsg.playground.computer'),
    'token' => env('LOCAL_STUDIO_RELAY_TOKEN'),
    'folder' => env('LOCAL_STUDIO_BUCKET_FOLDER', 'comfyui'),
    'cdn' => env('LOCAL_STUDIO_CLOUDFRONT_URL'),
    'replicate' => env('REPLICATE_API_TOKEN'),
];
