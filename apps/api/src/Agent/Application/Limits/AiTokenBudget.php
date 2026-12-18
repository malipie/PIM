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
        public int $additionalAvailableMicrotokens = 0,
    ) {
    }

    public function retryAtFor(int $requiredMicrotokens): ?DateTimeImmutable
    {
        $renewals = [];
        foreach ([$this->month, $this->day, $this->week] as $window) {
            if ($window->availableMicrotokens() + ($window === $this->month ? $this->additionalAvailableMicrotokens : 0) < $requiredMicrotokens && null !== $window->renewsAt) {
                $renewals[] = $window->renewsAt;
            }
        }

        return [] === $renewals ? null : max($renewals);
    }

    public function availableMicrotokens(): int
    {
        return min($this->month->availableMicrotokens() + $this->additionalAvailableMicrotokens, $this->day->availableMicrotokens(), $this->week->availableMicrotokens());
    }
}
