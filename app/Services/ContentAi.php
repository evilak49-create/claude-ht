<?php

namespace App\Services;

use App\Models\SystemConfiguration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ContentAi
{
    public const CONFIGURATION_KEY = 'ai.default';

    public function settings(): array
    {
        return SystemConfiguration::read(self::CONFIGURATION_KEY) ?? (array) config('content-ai');
    }

    public function configured(): bool
    {
        $settings = $this->settings();

        return filled($settings['endpoint'] ?? null) && filled($settings['model'] ?? null);
    }

    public function complete(string $instruction, array $input, ?int $maximumTimeout = null): string
    {
        return $this->requestCompletion($this->settings(), $instruction, $input, $maximumTimeout);
    }

    public function test(array $settings): void
    {
        $this->requestCompletion($settings, 'Reply only with OK.', ['connection_test' => true]);
    }

    private function requestCompletion(array $settings, string $instruction, array $input, ?int $maximumTimeout = null): string
    {
        if (blank($settings['endpoint'] ?? null) || blank($settings['model'] ?? null)) {
            throw new RuntimeException('Content AI endpoint and model are required.');
        }

        $timeout = max(1, (int) ($settings['timeout'] ?? 15));
        $client = Http::acceptJson()->asJson()
            ->timeout($maximumTimeout === null ? $timeout : min($timeout, $maximumTimeout))->withoutRedirecting();
        if (filled($settings['provider'] ?? null)) {
            $client->withOptions(app(PublicServiceEndpoint::class)->requestOptions($settings['endpoint']));
        }
        if (filled($settings['key'] ?? null)) {
            $client->withToken($settings['key']);
        }

        $response = $client->post($settings['endpoint'], [
            'model' => $settings['model'],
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
