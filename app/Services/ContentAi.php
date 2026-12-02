<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class ContentAi
{
    public function configured(): bool
    {
        return filled(config('content-ai.endpoint')) && filled(config('content-ai.model'));
    }

    public function complete(string $instruction, array $input): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('Content AI endpoint and model are required.');
        }

        $client = Http::acceptJson()->asJson()->timeout(config('content-ai.timeout'))->withoutRedirecting();
        if (filled(config('content-ai.key'))) {
            $client->withToken(config('content-ai.key'));
        }

        $response = $client->post(config('content-ai.endpoint'), [
            'model' => config('content-ai.model'),
            'messages' => [
                ['role' => 'system', 'content' => $instruction],
                ['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
        ])->throw();
        $answer = $response->json('choices.0.message.content');
        if (! is_string($answer) || trim($answer) === '') {
            throw new RuntimeException('Content AI did not return a message.');
        }

        return trim($answer);
    }
}
