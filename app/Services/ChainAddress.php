<?php

namespace App\Services;

use Closure;

class ChainAddress
{
    public static function normalize(string $network, string $address): ?string
    {
        $address = trim($address);
        if ($network === 'BEP20') {
            if (! preg_match('/\A0x[0-9a-f]{40}\z/i', $address) || strtolower($address) === '0x'.str_repeat('0', 40)) {
                return null;
            }

            return strtolower($address);
        }

        if ($network !== 'TRC20' || ! preg_match('/\AT[1-9A-HJ-NP-Za-km-z]{33}\z/', $address)) {
            return null;
        }

        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $bytes = array_fill(0, 25, 0);
        foreach (str_split($address) as $character) {
            $carry = strpos($alphabet, $character);
            foreach ($bytes as $index => $byte) {
                $carry += $byte * 58;
                $bytes[$index] = $carry & 255;
                $carry >>= 8;
            }
        }
        $decoded = pack('C*', ...array_reverse($bytes));
        $payload = substr($decoded, 0, 21);
        $checksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);

        return $decoded[0] === "\x41" && hash_equals($checksum, substr($decoded, 21)) ? $address : null;
    }

    public static function rule(string $network): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($network): void {
            if (! is_string($value) || self::normalize($network, $value) === null) {
                $fail("请输入有效的 {$network} 地址。");
            }
        };
    }
}
