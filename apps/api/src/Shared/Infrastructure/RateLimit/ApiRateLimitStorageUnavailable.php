<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimit;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

final class ApiRateLimitStorageUnavailable extends ServiceUnavailableHttpException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(5, $message, $previous);
    }
}
