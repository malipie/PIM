<?php

declare(strict_types=1);

namespace App\Agent\Application\Run;

use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Infrastructure\Anthropic\AgentModelSelector;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Identity\Contracts\Byok\AgentModel;

/**
 * Per-call USD cost at Claude API list rates. Cost feeds agent_runs
 * accounting and the tenant's daily/monthly limits.
 */
final readonly class UsageCostCalculator
{
    public function __construct(
        private AgentModelSelector $models,
        private float $defaultInputPerMtok,
        private float $defaultOutputPerMtok,
        private float $schemaInputPerMtok,
        private float $schemaOutputPerMtok,
        private ?CloudGlobalBudget $global = null,
    ) {
    }

    /**
     * @param int $requests number of requests with this same per-request usage (for estimates)
     *
     * @return numeric-string USD with 6 decimals
     */
    public function costUsd(string $model, int $inputTokens, int $outputTokens, int $cacheReadTokens = 0, int $cacheCreationTokens = 0, int $requests = 1): string
    {
        $response = new AgentLlmResponse('end_turn', [], $inputTokens, $outputTokens, $cacheReadTokens, $cacheCreationTokens);
        $tariff = $this->tariff($model, $inputTokens + $cacheReadTokens + $cacheCreationTokens);

        return number_format($tariff->picoUsd($response) * $requests / 1_000_000_000_000, 6, '.', '');
    }

    public function tariff(string $model, int $promptTokens, bool $cloud = false): UsageTariff
    {
        if ($cloud && null !== $this->global) {
            $custom = $this->global->tariff($model, $promptTokens > 100_000 ? 'long' : 'default');
            if (null !== $custom) {
                return $custom;
            }
        }
        // https://platform.claude.com/docs/en/about-claude/pricing
        // Haiku's long-context rate applies to every token in that request.
        [$in, $out, $cacheReadMultiplier] = match ($model) {
            AgentModel::HAIKU => $promptTokens > 100_000 ? [0.50, 2.50, 0.10] : [0.10, 0.50, 0.10],
            AgentModel::SONNET => [2.00, 10.00, 0.05],
            AgentModel::OPUS => [4.00, 20.00, 0.05],
            'claude-haiku-4-5', 'claude-haiku-4-5-20251001' => [1.00, 5.00, 0.10],
            'claude-sonnet-4-6' => [3.00, 15.00, 0.10],
            'claude-opus-4-8' => [5.00, 25.00, 0.10],
            $this->models->schemaModel() => [$this->schemaInputPerMtok, $this->schemaOutputPerMtok, 0.10],
            default => [$this->defaultInputPerMtok, $this->defaultOutputPerMtok, 0.10],
        };

        return UsageTariff::fromRates($in, $out, $cacheReadMultiplier);
    }

    /** @return numeric-string */
    public function responseCostUsd(string $model, AgentLlmResponse $response): string
    {
        return $this->costUsd($model, $response->inputTokens, $response->outputTokens, $response->cacheReadTokens, $response->cacheCreationTokens);
    }
}
