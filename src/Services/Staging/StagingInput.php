<?php

declare(strict_types=1);

namespace App\Services\Staging;

use Symfony\Component\Uid\Uuid;

/** The wire format uses decimal strings for Part-DB IDs, JSON numbers for quantities. */
final class StagingInput
{
    public static function id(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)
            || (int) $value > 2147483647) {
            throw new StagingException('invalid_request');
        }

        return (int) $value;
    }

    public static function parent(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : self::id($value);
    }

    public static function uuid(mixed $value): string
    {
        if (!is_string($value) || !Uuid::isValid($value)) {
            throw new StagingException('invalid_request');
        }

        return strtolower($value);
    }

    public static function text(mixed $value, int $limit = 255): string
    {
        if (!is_string($value) || str_contains($value, "\0") || mb_strlen($value) > $limit) {
            throw new StagingException('invalid_request');
        }

        return trim($value);
    }

    public static function amount(mixed $value): float
    {
        if ((!is_float($value) && !is_int($value)) || !is_finite($value) || $value < 0) {
            throw new StagingException('invalid_request');
        }

        return (float) $value;
    }
}
