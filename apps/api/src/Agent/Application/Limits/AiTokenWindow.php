<?php

declare(strict_types=1);

namespace App\Agent\Application\Limits;

use App\Agent\Application\Cost\UsageTariff;
use DateTimeImmutable;

final readonly class AiTokenWindow
{
    public function __construct(
        public int $limit,
        public int $consumedMicrotokens,
        public ?DateTimeImmutable $renewsAt,
        public int $reservedMicrotokens = 0,
    ) {
    }

    public function availableMicrotokens(): int
    {
        return max(0, $this->limit * UsageTariff::TOKEN_SCALE - $this->consumedMicrotokens - $this->reservedMicrotokens);
    }
}
