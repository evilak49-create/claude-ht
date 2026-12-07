<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DateTimeImmutable;

class RentalMailRules
{
    public static function provider(string $email): ?string
    {
        return match (self::domain($email)) {
            'gmail.com', 'googlemail.com' => 'gmail',
            'outlook.com', 'hotmail.com', 'live.com', 'msn.com' => 'outlook',
            default => null,
        };
    }

    public static function domain(string $email): string
    {
        return strtolower(substr(strrchr($email, '@') ?: '@', 1));
    }

    public static function matchesDomain(string $domain, string $official): bool
    {
        return $official !== '' && ($domain === $official || str_ends_with($domain, '.'.$official));
    }

    public static function pattern(string $expression): string
    {
        return '~(*LIMIT_MATCH=100000)(*LIMIT_DEPTH=1000)'.str_replace('~', '\\~', $expression).'~iu';
    }

    public static function extract(string $expression, string $text): ?string
    {
        return @preg_match(self::pattern($expression), $text, $matches) === 1 ? trim($matches[1] ?? $matches[0]) : null;
    }

    public static function date(string $captured): ?string
    {
        $captured = trim($captured);
        $formats = ['Y-m-d', 'Y/m/d', 'j F Y', 'j M Y', 'F j, Y', 'M j, Y', 'F j Y', 'Y年n月j日'];
        if (preg_match('/\A(\d{1,2})([.\/-])(\d{1,2})\2(\d{4})\z/', $captured, $parts)) {
            [, $first, $separator, $second] = $parts;
            if ((int) $first > 12 || $first === $second) {
                $formats[] = 'j'.$separator.'n'.$separator.'Y';
            } elseif ((int) $second > 12) {
                $formats[] = 'n'.$separator.'j'.$separator.'Y';
            }
        }
        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $captured);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date && ! $errors) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    public static function normalizeLanguage(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/(a sua|sua|tu|su|votre) (assinatura|suscripción|abonnement)/u', 'your subscription', $text);
        $text = preg_replace('/(?:expira em|expira el|caduca el|expire le|vence em|vence el)/u', 'expires on', $text);
        $months = [
            ['janeiro', 'enero', 'janvier'], ['fevereiro', 'febrero', 'février'], ['março', 'marzo', 'mars'],
            ['abril', 'avril'], ['maio', 'mayo', 'mai'], ['junho', 'junio', 'juin'],
            ['julho', 'julio', 'juillet'], ['agosto', 'août'], ['setembro', 'septiembre', 'septembre'],
            ['outubro', 'octubre', 'octobre'], ['novembro', 'noviembre', 'novembre'], ['dezembro', 'diciembre', 'décembre'],
        ];
        foreach ($months as $index => $translations) {
            $name = DateTimeImmutable::createFromFormat('!n', (string) ($index + 1))->format('F');
            $names = implode('|', $translations);
            $text = preg_replace('/(?<=\d)\s+(?:de\s+)?(?:'.$names.')\s+(?:de\s+)?(?=\d{4}\b)/u', ' '.$name.' ', $text);
        }

        return $text;
    }

    public static function remainingDays(string $date): int
    {
        return (int) CarbonImmutable::today(BusinessCalendar::TIMEZONE)->diffInDays(
            CarbonImmutable::parse($date, BusinessCalendar::TIMEZONE),
        );
    }
}
