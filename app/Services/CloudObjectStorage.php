<?php

namespace App\Services;

use AlibabaCloud\Oss\V2 as Oss;
use App\Models\StorageProfile;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class CloudObjectStorage
{
    public const PROVIDERS = ['amazon_s3' => 'Amazon S3', 'alibaba_oss' => '阿里云 OSS'];

    /** Verify a fresh random object both with the SDK and through the public delivery domain. */
    public function test(StorageProfile $profile): void
    {
        $settings = $profile->settings;
        $endpoint = app(PublicServiceEndpoint::class);
        if (filled($settings['endpoint'] ?? null)) {
            $host = $endpoint->host($settings['endpoint']);
            $pattern = $profile->provider === 'amazon_s3'
                ? '/\A(?:[a-z0-9-]+\.)*s3[a-z0-9-]*(?:\.[a-z0-9-]+)*\.amazonaws\.com(?:\.cn)?\z/'
                : '/\Aoss-[a-z0-9-]+\.aliyuncs\.com\z/';
            if (! preg_match($pattern, $host)) {
                throw new InvalidArgumentException('请输入对应存储服务商的官方 Endpoint。');
            }
        }
        $options = $endpoint->requestOptions($settings['access_url']);
        $key = 'images/storage-checks/'.Str::uuid().'.txt';
        $content = Str::random(48);
        $client = $this->client($profile);
        $bucket = $settings['bucket'];
        $uploaded = false;
        try {
            $this->upload($client, $bucket, $key, $content, 'text/plain');
            $uploaded = true;
            $download = $client instanceof S3Client
                ? (string) $client->getObject(['Bucket' => $bucket, 'Key' => $key])['Body']
                : $client->getObject(new Oss\Models\GetObjectRequest($bucket, $key))->body->getContents();
            $delivery = Http::withOptions($options)->withoutRedirecting()->timeout(10)
                ->get($this->url($profile, $key));
            if ($download !== $content || ! $delivery->successful() || $delivery->body() !== $content) {
                throw new RuntimeException('对象读取或访问域名校验失败。');
            }
        } finally {
            if ($uploaded) {
                $this->remove($client, $bucket, $key);
            }
        }
    }

    public function put(StorageProfile $profile, string $key, mixed $body, string $contentType): void
    {
        $this->upload($this->client($profile), $profile->settings['bucket'], $key, $body, $contentType);
    }

    public function delete(StorageProfile $profile, string $key): void
    {
        $this->remove($this->client($profile), $profile->settings['bucket'], $key);
    }

    public function url(StorageProfile $profile, string $key): string
    {
        return rtrim($profile->settings['access_url'], '/').'/'.implode('/', array_map(rawurlencode(...), explode('/', $key)));
    }

    private function client(StorageProfile $profile): S3Client|Oss\Client
    {
        $settings = $profile->settings;
        if ($profile->provider === 'amazon_s3') {
            return new S3Client([
                'version' => 'latest',
                'region' => $settings['region'],
                'credentials' => ['key' => $settings['access_key'], 'secret' => $settings['secret']],
                'retries' => 1,
                'http' => ['timeout' => 10, 'connect_timeout' => 4, 'allow_redirects' => false],
                ...(! empty($settings['endpoint']) ? ['endpoint' => $settings['endpoint']] : []),
            ]);
        }
        if ($profile->provider !== 'alibaba_oss') {
            throw new InvalidArgumentException('存储服务商无效。');
        }

        $config = Oss\Config::loadDefault()->setRegion($settings['region'])
            ->setCredentialsProvider(new Oss\Credentials\StaticCredentialsProvider($settings['access_key'], $settings['secret']))
            ->setConnectTimeout(4)->setReadwriteTimeout(10)->setRetryMaxAttempts(2);
        if (filled($settings['endpoint'] ?? null)) {
            $config->setEndpoint($settings['endpoint']);
        }

        return new Oss\Client($config);
    }

    private function upload(S3Client|Oss\Client $client, string $bucket, string $key, mixed $body, string $contentType): void
    {
        if ($client instanceof S3Client) {
            $client->putObject(['Bucket' => $bucket, 'Key' => $key, 'Body' => $body, 'ContentType' => $contentType]);

            return;
        }

        $request = new Oss\Models\PutObjectRequest($bucket, $key, contentType: $contentType);
        $request->body = Oss\Utils::streamFor($body);
        $client->putObject($request);
    }

    private function remove(S3Client|Oss\Client $client, string $bucket, string $key): void
    {
        if ($client instanceof S3Client) {
            $client->deleteObject(['Bucket' => $bucket, 'Key' => $key]);

            return;
        }

        $client->deleteObject(new Oss\Models\DeleteObjectRequest($bucket, $key));
    }
}
