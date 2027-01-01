<?php

declare(strict_types=1);

namespace App\Services\Staging;

final class StagingException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct('staging.error.'.$errorCode, match ($errorCode) {
            'invalid_request' => 400,
            'forbidden' => 403,
            'not_found' => 404,
            default => 409,
        });
    }
}
