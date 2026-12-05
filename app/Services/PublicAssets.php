<?php

namespace App\Services;

use App\Models\CloudAsset;
use App\Models\StorageProfile;
use App\Models\SystemConfiguration;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;

class PublicAssets
{
    public const DEFAULT_KEY = 'storage.default';

    public function __construct(private readonly CloudObjectStorage $objects) {}

    public function store(UploadedFile $file, string $directory): string
    {
        $default = SystemConfiguration::read(self::DEFAULT_KEY)['profile_id'] ?? null;
        if ($default === null) {
            $path = $file->store($directory, 'public');
            if ($path === false) {
                throw new RuntimeException('文件保存失败。');
            }

            return '/storage/'.$path;
        }

        $profile = StorageProfile::query()->findOrFail($default);
        $key = $file->hashName(str_starts_with($directory, 'images/') ? $directory : 'images/'.$directory);
        $body = $file instanceof TemporaryUploadedFile ? $file->readStream() : fopen($file->getRealPath(), 'rb');
        if ($body === false) {
            throw new RuntimeException('无法读取上传文件。');
        }
        try {
            $this->objects->put($profile, $key, $body, $file->getMimeType() ?? 'application/octet-stream');
            $url = $this->objects->url($profile, $key);
            try {
                CloudAsset::create([
                    'object_key' => $key, 'url' => $url, 'url_hash' => hash('sha256', $url),
                    'storage_profile_id' => $profile->id,
                ]);
            } catch (Throwable $exception) {
                $this->objects->delete($profile, $key);
                throw $exception;
            }

            return $url;
        } catch (Throwable) {
            throw new RuntimeException('对象存储上传失败。');
        } finally {
            if (is_resource($body)) {
                fclose($body);
            }
        }
    }

    public function delete(string $path): void
    {
        if (! str_starts_with($path, 'https://')) {
            Storage::disk('public')->delete(str_starts_with($path, '/storage/') ? substr($path, 9) : $path);

            return;
        }

        $asset = CloudAsset::query()->where('url_hash', hash('sha256', $path))->first();
        if ($asset === null) {
            return;
        }
        $this->objects->delete($asset->storageProfile, $asset->object_key);
        $asset->delete();
    }
}
