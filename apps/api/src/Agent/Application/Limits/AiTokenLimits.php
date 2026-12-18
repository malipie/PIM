<?php

declare(strict_types=1);

namespace App\Agent\Application\Limits;

use App\Shared\Domain\Tenant;
use InvalidArgumentException;

/** Subscription and rolling limits in whole billing tokens. */
final readonly class AiTokenLimits
{
    public function __construct(
        public int $monthly,
        public int $daily,
        public int $weekly,
    ) {
        if ($daily < 0 || $weekly < $daily || $monthly < $weekly || $monthly > 1_000_000_000) {
            throw new InvalidArgumentException('AI limits must satisfy 0 <= daily <= weekly <= monthly <= 1 billion tokens.');
        }
    }

    public static function forPlan(string $plan): self
    {
        return match ($plan) {
            Tenant::PLAN_STARTER => new self(9_000_000, 900_000, 2_250_000),
            Tenant::PLAN_PRO => new self(27_000_000, 2_700_000, 6_750_000),
            // Enterprise requires an explicit allocation.
            default => new self(0, 0, 0),
        };
    }
}
