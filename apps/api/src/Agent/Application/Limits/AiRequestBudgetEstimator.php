<?php

declare(strict_types=1);

namespace App\Agent\Application\Limits;

use App\Agent\Domain\Exception\AgentLimitExceededException;

use const JSON_THROW_ON_ERROR;

/** Conservative input bound for the text and JSON messages sent by the agent. */
final class AiRequestBudgetEstimator
{
    private const int MAX_CONTEXT = 100_000;
    private const int MAX_OUTPUT = 4_096;
    private const int PROVIDER_OVERHEAD = 4_096;

    /**
     * @param string|array<mixed> $system
     * @param array<mixed>        $messages
     * @param array<mixed>        $tools
     */
    public function inputBound(string|array $system, array $messages, array $tools, int $maxOutput): int
    {
        // BPE input tokens are bounded conservatively by the serialized bytes.
        // Include headroom for provider framing and hidden system messages.
        $bytes = \strlen(json_encode([$system, $messages, $tools], JSON_THROW_ON_ERROR));
        $bound = $bytes + self::PROVIDER_OVERHEAD;
        if ($bound > self::MAX_CONTEXT || $maxOutput > self::MAX_OUTPUT || $maxOutput <= 0) {
            throw AgentLimitExceededException::contextLimit(self::MAX_CONTEXT, self::MAX_OUTPUT);
        }

        return $bound;
    }
}
