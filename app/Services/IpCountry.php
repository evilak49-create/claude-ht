<?php

namespace App\Services;

use Collator;
use Locale;
use MaxMind\Db\Reader;
use MaxMind\Db\Reader\InvalidDatabaseException;
use ResourceBundle;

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

        $name = Locale::getDisplayRegion('und_'.$code, 'zh_CN');

        return $name && $name !== $code ? $name : '—';
    }

    public static function options(): array
    {
        static $options;

        if ($options !== null) {
            return $options;
        }

        $options = [];
        $countries = ResourceBundle::create('zh_CN', 'ICUDATA-region')?->get('Countries');
        foreach ($countries ?? [] as $code => $label) {
            if (preg_match('/^[A-Z]{2}$/D', $code) && ! in_array($code, ['EU', 'EZ', 'QO', 'UN', 'XA', 'XB', 'ZZ'], true)) {
                $options[$code] = $label;
            }
        }

        (new Collator('zh_CN'))->asort($options);

        return $options;
    }
}
