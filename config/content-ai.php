<?php

return [
    'endpoint' => env('CONTENT_AI_ENDPOINT'),
    'key' => env('CONTENT_AI_KEY'),
    'model' => env('CONTENT_AI_MODEL'),
    'timeout' => (int) env('CONTENT_AI_TIMEOUT', 15),
];
