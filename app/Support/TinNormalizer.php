<?php

namespace App\Support;

final class TinNormalizer
{
    public static function normalize(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $tin = trim((string) $value);

        if ($tin === '' || !preg_match('/^[0-9]{1,10}$/', $tin)) {
            return null;
        }

        return str_pad($tin, 10, '0', STR_PAD_LEFT);
    }

    public static function isValid(mixed $value): bool
    {
        return self::normalize($value) !== null;
    }
}