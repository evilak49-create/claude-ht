<?php

namespace App\Services;

use Locale;
use MaxMind\Db\Reader;
use MaxMind\Db\Reader\InvalidDatabaseException;

final class IpCountry
{
    public static function resolve(?string $ip): ?string
    {
        $database = resource_path('geo/user-country.mmdb');
        if (! $ip || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || ! is_readable($database)) {
            return null;
        }

        try {
            $reader = new Reader($database);
            try {
                return $reader->get($ip)['country']['iso_code'] ?? null;
            } finally {
                $reader->close();
            }
        } catch (InvalidDatabaseException|\InvalidArgumentException|\UnexpectedValueException $exception) {
            report($exception);

            return null;
        }
    }

    public static function name(?string $country): string
    {
        $code = strtoupper(trim($country ?? ''));

        if (! preg_match('/^[A-Z]{2}$/D', $code) || $code === 'ZZ') {
            return '—';
        }

        return Locale::getDisplayRegion('und_'.$code, 'zh_CN') ?: $code;
    }
}
