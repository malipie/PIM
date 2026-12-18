<?php

declare(strict_types=1);

namespace App\Agent\Application\Limits;

use DateTimeImmutable;

/** One shared budget for all users in a tenant. */
final readonly class AiTokenBudget
{
    public function __construct(
        public AiTokenWindow $month,
        public AiTokenWindow $day,
        public AiTokenWindow $week,
    ) {
    }

    public function retryAtFor(int $requiredMicrotokens): ?DateTimeImmutable
    {
        $renewals = [];
        foreach ([$this->month, $this->day, $this->week] as $window) {
            if ($window->availableMicrotokens() < $requiredMicrotokens && null !== $window->renewsAt) {
                $renewals[] = $window->renewsAt;
            }
        }

        return [] === $renewals ? null : max($renewals);
    }

    public function availableMicrotokens(): int
    {
        return min($this->month->availableMicrotokens(), $this->day->availableMicrotokens(), $this->week->availableMicrotokens());
    }
}
