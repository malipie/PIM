<?php

declare(strict_types=1);

namespace App\Agent\Application\Limits;

/** One shared budget for all users in a tenant. */
final readonly class AiTokenBudget
{
    public function __construct(
        public AiTokenWindow $month,
        public AiTokenWindow $day,
        public AiTokenWindow $week,
    ) {
    }

    public function availableMicrotokens(): int
    {
        return min($this->month->availableMicrotokens(), $this->day->availableMicrotokens(), $this->week->availableMicrotokens());
    }
}
