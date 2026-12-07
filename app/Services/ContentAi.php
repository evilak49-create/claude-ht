<?php

namespace App\Services;

use App\Models\SystemConfiguration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ContentAi
{
    public const CONFIGURATION_KEY = 'ai.default';

    public const DEEPSEEK_ENDPOINT = 'https://api.deepseek.com/chat/completions';

    public const DEEPSEEK_MODEL = 'deepseek-flash';

    public function settings(): array
    {
        $stored = SystemConfiguration::read(self::CONFIGURATION_KEY);
        if ($stored !== null) {
            return $stored;
        }

        $settings = (array) config('content-ai');
        if (blank($settings['endpoint'] ?? null) && blank($settings['model'] ?? null)) {
            $settings = array_replace($settings, ['endpoint' => self::DEEPSEEK_ENDPOINT, 'model' => self::DEEPSEEK_MODEL]);
        }
        if (self::isDeepSeekEndpoint($settings['endpoint'] ?? '')) {
            $settings['provider'] = 'DeepSeek';
        }

        return $settings;
    }

    public function configured(): bool
    {
        $settings = $this->settings();

        return filled($settings['endpoint'] ?? null) && filled($settings['model'] ?? null)
            && (! self::isDeepSeekEndpoint($settings['endpoint']) || filled($settings['key'] ?? null));
    }

    public static function isDeepSeekEndpoint(string $endpoint): bool
    {
        return strtolower((string) parse_url($endpoint, PHP_URL_HOST)) === 'api.deepseek.com';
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
        $deepSeek = self::isDeepSeekEndpoint($settings['endpoint']);
        if ($deepSeek && blank($settings['key'] ?? null)) {
            throw new RuntimeException('The DeepSeek API key is required.');
        }

        $timeout = max(1, (int) ($settings['timeout'] ?? 15));
        $client = Http::acceptJson()->asJson()
            ->timeout($maximumTimeout === null ? $timeout : min($timeout, $maximumTimeout))->withoutRedirecting();
        if ($deepSeek || filled($settings['provider'] ?? null)) {
            $client->withOptions(app(PublicServiceEndpoint::class)->requestOptions($settings['endpoint']));
        }
        if (filled($settings['key'] ?? null)) {
            $client->withToken($settings['key']);
        }

        $body = [
            'model' => $settings['model'],
            'messages' => [
                ['role' => 'system', 'content' => $instruction],
                ['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
        ];
        if ($deepSeek) {
            $body['thinking'] = ['type' => 'disabled'];
        }
        $response = $client->post($settings['endpoint'], $body)->throw();
        $answer = $response->json('choices.0.message.content');
        if (! is_string($answer) || trim($answer) === '') {
            throw new RuntimeException('Content AI did not return a message.');
        }

        return trim($answer);
    }
}
