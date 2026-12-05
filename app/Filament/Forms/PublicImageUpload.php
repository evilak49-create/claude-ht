<?php

namespace App\Filament\Forms;

use App\Services\PublicAssets;
use Filament\Forms\Components\FileUpload;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

class PublicImageUpload extends FileUpload
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->disk('public')
            ->visibility('public')
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
            ->maxSize(2048)
            ->imagePreviewHeight('120')
            ->preventFilePathTampering()
            ->fetchFileInformation(false)
            ->helperText('支持 JPG、PNG、WebP、GIF，单张不超过 2 MB。');
    }

    public function saveUploadedFile(TemporaryUploadedFile $file): ?string
    {
        try {
            return app(PublicAssets::class)->store($file, $this->getDirectory() ?? 'images');
        } catch (RuntimeException) {
            throw ValidationException::withMessages([$this->getStatePath() => '图片保存失败，请重新上传。']);
        }
    }

    public function getUploadedFile(string $file, string|array|null $storedFileNames): ?array
    {
        if (str_starts_with($file, '/storage/')) {
            return parent::getUploadedFile(substr($file, strlen('/storage/')), $storedFileNames);
        }

        return [
            'name' => basename(parse_url($file, PHP_URL_PATH) ?: $file),
            'size' => 0,
            'type' => null,
            'url' => url($file),
        ];
    }
}
