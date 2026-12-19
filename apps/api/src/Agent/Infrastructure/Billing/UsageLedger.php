<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Agent\Application\Cost\UsageAttribution;
use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Application\Run\UsageCostCalculator;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Doctrine\RlsTenantGuard;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;
use Symfony\Component\Uid\Uuid;

use const JSON_THROW_ON_ERROR;

/** The provider response ID deduplicates settlement, never a new paid request. */
final readonly class UsageLedger
{
    public function __construct(
        private Connection $connection,
        private UsageCostCalculator $costs,
        private ?AiTokenQuotaService $quotas = null,
    ) {
    }

    public function record(Tenant $tenant, string $model, AgentLlmResponse $response, ?UsageAttribution $attribution, string $funding = 'byok', ?DateTimeImmutable $recordedAt = null, ?UsageTariff $tariffOverride = null, ?string $planOverride = null): bool
    {
        if (null === $response->providerMessageId || '' === $response->providerMessageId) {
            throw new LogicException('Cannot settle AI usage without a provider response ID.');
        }

        $tariff = $tariffOverride ?? $this->costs->tariff($model, $response->inputTokens + $response->cacheReadTokens + $response->cacheCreationTokens, 'cloud' === $funding);
        // The independent connection uses the same restricted runtime role.
        new RlsTenantGuard($this->connection)->reassert($tenant);

        // tenant-safe: all rows carry the bound tenant; FORCE RLS rejects foreign rows.
        return 1 === $this->connection->executeStatement(<<<'SQL'
            INSERT INTO agent_usage_entries
              (id, tenant_id, provider_message_id, user_id, run_id, operation, funding, model, tariff_version, rates,
               input_tokens, output_tokens, cache_read_tokens, cache_creation_tokens, billing_microtokens, cost_pico_usd, recorded_at, plan_snapshot)
            VALUES (:id, :tenant, :provider, :user, :run, :operation, :funding, :model, :tariff, CAST(:rates AS jsonb),
                    :input, :output, :cache_read, :cache_creation, :billing, :cost, COALESCE(CAST(:recorded AS timestamp), date_trunc('second', clock_timestamp() AT TIME ZONE 'UTC')), :plan)
            ON CONFLICT (tenant_id, provider_message_id) DO NOTHING
            SQL, [
            'id' => Uuid::v7()->toRfc4122(),
            'tenant' => $tenant->getId()->toRfc4122(),
            'provider' => $response->providerMessageId,
            'user' => $attribution?->userId->toRfc4122(),
            'run' => $attribution?->runId?->toRfc4122(),
            'operation' => $attribution->operation ?? 'unattributed',
            'funding' => $funding,
            'model' => $model,
            'tariff' => $tariff->version,
            'plan' => $planOverride ?? $this->quotas?->plan($tenant) ?? $tenant->getPlan(),
            'rates' => json_encode($tariff->rates(), JSON_THROW_ON_ERROR),
            'input' => $response->inputTokens,
            'output' => $response->outputTokens,
            'cache_read' => $response->cacheReadTokens,
            'cache_creation' => $response->cacheCreationTokens,
            'billing' => $tariff->billingMicrotokens($response),
            'cost' => $tariff->picoUsd($response),
            'recorded' => $recordedAt?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);
    }
}
