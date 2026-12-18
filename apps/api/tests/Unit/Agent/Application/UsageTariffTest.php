<?php

declare(strict_types=1);

namespace App\Tests\Unit\Agent\Application;

use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Application\Run\UsageCostCalculator;
use App\Agent\Infrastructure\Anthropic\AgentModelSelector;
use App\Identity\Contracts\Byok\AgentModel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UsageTariffTest extends TestCase
{
    #[Test]
    public function fractionalCacheChargesAccumulateWithoutWholeTokenRounding(): void
    {
        $costs = new UsageCostCalculator(new AgentModelSelector(AgentModel::SONNET, AgentModel::OPUS), 3.0, 15.0, 5.0, 25.0);
        $response = new AgentLlmResponse('end_turn', [], 0, 0, 1);
        $tariff = $costs->tariff(AgentModel::SONNET, 1);
        self::assertSame(50_000, $tariff->billingMicrotokens($response));
        self::assertSame(UsageTariff::TOKEN_SCALE, $tariff->billingMicrotokens($response) * 20);
        self::assertSame(100_000, $tariff->picoUsd($response));
        self::assertSame(100_000, $costs->tariff(AgentModel::OPUS, 1)->billingMicrotokens($response));
    }

    #[Test]
    public function longContextRatesAreSelectedPerRequest(): void
    {
        $costs = new UsageCostCalculator(new AgentModelSelector(AgentModel::SONNET, AgentModel::OPUS), 3.0, 15.0, 5.0, 25.0);
        self::assertSame(100_000, $costs->tariff(AgentModel::HAIKU, 100_000)->input);
        self::assertSame(500_000, $costs->tariff(AgentModel::HAIKU, 100_001)->input);
    }
}
