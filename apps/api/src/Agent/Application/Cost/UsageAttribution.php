<?php

declare(strict_types=1);

namespace App\Agent\Application\Cost;

use Symfony\Component\Uid\Uuid;

/** Server-side attribution for a paid model request. */
final readonly class UsageAttribution
{
    public function __construct(
        public Uuid $userId,
        public string $operation,
        public ?Uuid $runId = null,
    ) {
    }
}
