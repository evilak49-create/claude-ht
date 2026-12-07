<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegistrationCaptcha
{
    public const LENGTH = 4;

    private const TTL = 300;

    public function issue(): array
    {
        $id = (string) Str::uuid();
        $answer = strtr(strtoupper(Str::random(self::LENGTH)), ['0' => '7', 'O' => 'X', 'I' => 'K', '1' => '4', 'L' => 'N']);
        $image = $this->image($answer);
        Cache::put($this->key($id), $this->digest($id, $answer), self::TTL);

        return ['id' => $id, 'image' => 'data:image/png;base64,'.base64_encode($image), 'expires_in' => self::TTL];
    }

    public function consume(string $id, string $answer): void
    {
        $key = $this->key($id);
        $digest = Cache::lock($key.':lock', 5)->get(fn () => Cache::pull($key));
        if (! is_string($digest) || ! hash_equals($digest, $this->digest($id, strtoupper(trim($answer))))) {
            throw ValidationException::withMessages(['captcha_answer' => '图片验证码错误或已过期。']);
        }
    }

    private function key(string $id): string
    {
        return 'registration-captcha:'.$id;
    }

    private function digest(string $id, string $answer): string
    {
        return hash_hmac('sha256', $id.':'.$answer, config('app.key'));
    }

    private function image(string $answer): string
    {
        $image = imagecreatetruecolor(120, 42);
        $paper = imagecolorallocate($image, 233, 244, 220);
        imagefill($image, 0, 0, $paper);
        for ($line = 0; $line < 7; $line++) {
            $color = imagecolorallocate($image, random_int(120, 180), random_int(145, 195), random_int(115, 165));
            imageline($image, random_int(0, 119), random_int(0, 41), random_int(0, 119), random_int(0, 41), $color);
        }
        foreach (str_split($answer) as $index => $letter) {
            $glyph = imagecreatetruecolor(13, 19);
            imagealphablending($glyph, false);
            imagesavealpha($glyph, true);
            $transparent = imagecolorallocatealpha($glyph, 0, 0, 0, 127);
            imagefill($glyph, 0, 0, $transparent);
            imagechar($glyph, 5, 2, 1, $letter, imagecolorallocate($glyph, random_int(18, 52), 62, 42));
            $large = imagecreatetruecolor(26, 38);
            imagealphablending($large, false);
            imagesavealpha($large, true);
            imagecopyresized($large, $glyph, 0, 0, 0, 0, 26, 38, 13, 19);

            $rotated = imagerotate($large, random_int(-12, 12), $transparent);
            $width = imagesx($rotated);
            $height = imagesy($rotated);
            imagecopy($image, $rotated, 15 + $index * 24 - intdiv($width, 2), 21 + random_int(-2, 2) - intdiv($height, 2), 0, 0, $width, $height);
        }
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }
}
