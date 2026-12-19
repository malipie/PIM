<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Agent\Application\Cost\AiQuotaAlertService;
use App\Agent\Application\Cost\UsageAttribution;
use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Application\Run\UsageCostCalculator;
use App\Agent\Domain\Exception\AgentLimitExceededException;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Doctrine\RlsTenantGuard;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

use const JSON_THROW_ON_ERROR;

/** All reservations and settlement for a tenant serialize on one database lock. */
final readonly class AiTokenReservationService
{
    private const int TENANT_CONCURRENCY = 4;
    private const int USER_CONCURRENCY = 2;
    private const int USER_DAILY_PROVIDER_TOKENS = 500_000;

    public function __construct(
        private Connection $connection,
        private AiTokenQuotaService $quotas,
        private UsageLedger $ledger,
        private UsageCostCalculator $costs,
        private ?CloudGlobalBudget $global = null,
        private ?LoggerInterface $logger = null,
        private ?AiQuotaAlertService $alerts = null,
        private ?PlatformUsagePublisher $publisher = null,
        private ?AiTokenPackages $packages = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function reserve(Tenant $tenant, string $model, int $inputBound, int $maxOutput, string $funding, ?UsageAttribution $attribution): Uuid
    {
        $standard = $this->costs->tariff($model, 0, 'cloud' === $funding);
        $long = $this->costs->tariff($model, 100_001, 'cloud' === $funding);
        $pricing = json_encode(['default' => $standard->snapshot(), 'long' => $long->snapshot(), 'plan' => $this->quotas->plan($tenant)], JSON_THROW_ON_ERROR);
        // Reserve the highest possible input category and context tier.
        $maximum = $standard->maximumBillingMicrotokens($inputBound, $maxOutput);
        if ($inputBound > 100_000) {
            $maximum = max($maximum, $long->maximumBillingMicrotokens($inputBound, $maxOutput));
        }
        $id = Uuid::v7();
        $this->connection->transactional(function () use ($tenant, $model, $inputBound, $maxOutput, $funding, $attribution, $maximum, $id, $pricing): void {
            $this->lock($tenant);
            $now = ($this->clock?->now() ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
            $tenantId = $tenant->getId()->toRfc4122();
            $userId = $attribution?->userId->toRfc4122();
            // tenant-safe: explicit tenant_id and connection-bound RLS.
            $this->connection->executeStatement("UPDATE agent_token_reservations SET state = 'uncertain', resolution = 'Worker lease expired' WHERE tenant_id = :tenant AND state = 'active' AND expires_at <= :now", ['tenant' => $tenantId, 'now' => $now->format('Y-m-d H:i:s')]);
            // tenant-safe: count concurrent requests for the bound tenant and user.
            $active = $this->connection->fetchAssociative("SELECT COUNT(*) AS tenant_count, COUNT(*) FILTER (WHERE user_id = :user) AS user_count FROM agent_token_reservations WHERE tenant_id = :tenant AND state = 'active'", ['tenant' => $tenantId, 'user' => $userId]);
            if (self::integer($active['tenant_count'] ?? null) >= self::TENANT_CONCURRENCY || self::integer($active['user_count'] ?? null) >= self::USER_CONCURRENCY) {
                throw AgentLimitExceededException::concurrency();
            }
            if (null !== $userId) {
                $this->assertUserBudget($tenantId, $userId, $inputBound + $maxOutput, $now);
            }
            $packageHolds = [];
            if ('cloud' === $funding) {
                $budget = $this->quotas->snapshot($tenant, $now);
                if ($maximum > $budget->availableMicrotokens()) {
                    throw AgentLimitExceededException::budget($budget->retryAtFor($maximum));
                }
                $packageHolds = $this->packages?->hold($tenant, $now, max(0, $maximum - $budget->month->availableMicrotokens())) ?? [];
            }
            // tenant-safe: explicit tenant ID, protected by RLS and advisory lock.
            $this->connection->insert('agent_token_reservations', [
                'id' => $id->toRfc4122(),
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'run_id' => $attribution?->runId?->toRfc4122(),
                'operation' => $attribution->operation ?? 'unattributed',
                'funding' => $funding,
                'model' => $model,
                'reserved_microtokens' => $maximum,
                'reserved_provider_tokens' => $inputBound + $maxOutput,
                'created_at' => $now->format('Y-m-d H:i:s'),
                'expires_at' => $now->modify('+15 minutes')->format('Y-m-d H:i:s'),
                'state' => 'active',
                'pricing_snapshot' => $pricing,
                'package_holds' => [] === $packageHolds ? null : json_encode($packageHolds, JSON_THROW_ON_ERROR),
            ]);
        });

        if ('cloud' === $funding && null !== $this->global) {
            $this->syncPending($tenant);
            try {
                $this->global->reserve($tenant->getCode(), $id, $maximum);
            } catch (Throwable $failure) {
                // No provider call occurred. Release the local hold; a remote
                // outcome that cannot be confirmed remains fail-closed.
                $this->fail($tenant, $id, true);
                throw $failure;
            }
        }

        return $id;
    }

    public function settle(Tenant $tenant, Uuid $id, string $model, AgentLlmResponse $response, ?UsageAttribution $attribution, string $funding, ?DateTimeImmutable $recordedAt = null, ?string $reason = null): void
    {
        $this->connection->transactional(function () use ($tenant, $id, $model, $response, $attribution, $funding, $recordedAt, $reason): void {
            $this->lock($tenant);
            $parameters = ['tenant' => $tenant->getId()->toRfc4122(), 'id' => $id->toRfc4122()];
            // tenant-safe: explicit tenant_id and RLS. The provider receipt and reservation transition are atomic.
            $reservation = $this->connection->fetchAssociative('SELECT state, model, funding, pricing_snapshot, reserved_microtokens, package_holds FROM agent_token_reservations WHERE tenant_id = :tenant AND id = :id', $parameters);
            if (false === $reservation || $reservation['model'] !== $model || $reservation['funding'] !== $funding) {
                throw new LogicException('AI reservation does not match the provider response.');
            }
            if ('settled' === $reservation['state']) {
                return;
            }
            $tariff = $this->receiptTariff($model, $response, $reservation['pricing_snapshot']);
            $inserted = $this->ledger->record($tenant, $model, $response, $attribution, $funding, $recordedAt, $tariff, $this->receiptPlan($reservation['pricing_snapshot']));
            $packageConsumed = $inserted && 'released' !== $reservation['state'] ? AiTokenPackages::settle($reservation['package_holds'], self::integer($reservation['reserved_microtokens']), $tariff->billingMicrotokens($response)) : [];
            $this->connection->executeStatement('UPDATE agent_token_reservations SET package_consumed = CAST(:packages AS jsonb), state = :state, resolution = :provider, global_sync_pending = :pending, reconciliation_reason = :reason WHERE tenant_id = :tenant AND id = :id', $parameters + ['packages' => [] === $packageConsumed ? null : json_encode($packageConsumed, JSON_THROW_ON_ERROR), 'state' => $inserted ? 'settled' : 'released', 'provider' => $inserted ? $response->providerMessageId : 'Duplicate provider response', 'reason' => $reason, 'pending' => 'cloud' === $funding && null !== $this->global ? 'true' : 'false']);
        });
        if ('cloud' === $funding) {
            if (null !== $this->global) {
                $this->syncReservation($tenant, $id);
            }
            try {
                $this->alerts?->evaluate($tenant);
            } catch (Throwable) {
                $this->logger?->warning('AI allowance alert evaluation deferred.');
            }
        }
        $this->publisher?->syncTenant($tenant);
    }

    public function fail(Tenant $tenant, Uuid $id, bool $confirmedUncharged): void
    {
        $funding = $this->connection->transactional(function () use ($tenant, $id, $confirmedUncharged): mixed {
            $this->lock($tenant);
            // tenant-safe: explicit tenant id and connection-bound RLS. Uncertain calls retain the hold.
            $this->connection->executeStatement("UPDATE agent_token_reservations SET state = :state, resolution = :reason, global_sync_pending = (funding = 'cloud' AND :pending) WHERE tenant_id = :tenant AND id = :id AND state = 'active'", [
                'state' => $confirmedUncharged ? 'released' : 'uncertain',
                'pending' => $confirmedUncharged && null !== $this->global ? 'true' : 'false',
                'reason' => $confirmedUncharged ? 'Provider rejected the call before completion' : 'Provider outcome is uncertain',
                'tenant' => $tenant->getId()->toRfc4122(),
                'id' => $id->toRfc4122(),
            ]);

            return $this->connection->fetchOne('SELECT funding FROM agent_token_reservations WHERE tenant_id = :tenant AND id = :id', ['tenant' => $tenant->getId()->toRfc4122(), 'id' => $id->toRfc4122()]);
        });
        if ($confirmedUncharged && 'cloud' === $funding) {
            $this->syncReservation($tenant, $id);
        }
    }

    public function releaseConfirmedUncharged(Tenant $tenant, Uuid $id, string $reason): bool
    {
        if ('' === trim($reason)) {
            throw new InvalidArgumentException('A reconciliation reason is required.');
        }

        $released = $this->connection->transactional(function () use ($tenant, $id, $reason): bool {
            $this->lock($tenant);

            // tenant-safe: only a specific uncertain reservation of the bound tenant can be released.
            return 1 === $this->connection->executeStatement("UPDATE agent_token_reservations SET state = 'released', resolution = :reason, reconciliation_reason = :reason, global_sync_pending = (funding = 'cloud' AND :pending) WHERE tenant_id = :tenant AND id = :id AND (state = 'uncertain' OR (state = 'active' AND expires_at <= NOW() AT TIME ZONE 'UTC'))", ['tenant' => $tenant->getId()->toRfc4122(), 'id' => $id->toRfc4122(), 'reason' => $reason, 'pending' => null !== $this->global ? 'true' : 'false']);
        });
        if ($released) {
            $this->syncReservation($tenant, $id);
        }

        return $released;
    }

    public function reconcileCharged(Tenant $tenant, Uuid $id, AgentLlmResponse $receipt, string $reason): bool
    {
        if ('' === trim($reason) || min($receipt->inputTokens, $receipt->outputTokens, $receipt->cacheReadTokens, $receipt->cacheCreationTokens) < 0) {
            throw new InvalidArgumentException('Validated provider usage and reconciliation evidence are required.');
        }
        new RlsTenantGuard($this->connection)->reassert($tenant);
        // tenant-safe: operator can reconcile only this tenant's uncertain or expired request.
        $row = $this->connection->fetchAssociative("SELECT user_id::text, run_id::text, operation, model, funding, created_at FROM agent_token_reservations WHERE tenant_id = :tenant AND id = :id AND (state = 'uncertain' OR (state = 'active' AND expires_at <= NOW() AT TIME ZONE 'UTC'))", ['tenant' => $tenant->getId()->toRfc4122(), 'id' => $id->toRfc4122()]);
        if (false === $row || !\is_string($row['model']) || !\is_string($row['funding']) || !\is_string($row['created_at'])) {
            return false;
        }
        $attribution = \is_string($row['user_id']) && \is_string($row['operation'])
            ? new UsageAttribution(Uuid::fromString($row['user_id']), $row['operation'], \is_string($row['run_id']) ? Uuid::fromString($row['run_id']) : null)
            : null;
        $this->settle($tenant, $id, $row['model'], $receipt, $attribution, $row['funding'], new DateTimeImmutable($row['created_at'], new DateTimeZone('UTC')), $reason);

        return true;
    }

    public function syncPending(Tenant $tenant): int
    {
        new RlsTenantGuard($this->connection)->reassert($tenant);
        // tenant-safe: sync only this tenant's pending global settlements.
        $ids = $this->connection->fetchFirstColumn('SELECT id::text FROM agent_token_reservations WHERE tenant_id = :tenant AND global_sync_pending = TRUE ORDER BY created_at LIMIT 100', ['tenant' => $tenant->getId()->toRfc4122()]);
        $synced = 0;
        foreach ($ids as $id) {
            if (!\is_string($id) || !$this->syncReservation($tenant, Uuid::fromString($id))) {
                break;
            }
            ++$synced;
        }

        return $synced;
    }

    private function syncReservation(Tenant $tenant, Uuid $id): bool
    {
        if (null === $this->global) {
            return false;
        }
        new RlsTenantGuard($this->connection)->reassert($tenant);
        $parameters = ['tenant' => $tenant->getId()->toRfc4122(), 'id' => $id->toRfc4122()];
        // tenant-safe: join the confirmed receipt to the reservation in the same tenant.
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT r.state, u.billing_microtokens, u.recorded_at
              FROM agent_token_reservations r
              LEFT JOIN agent_usage_entries u ON u.tenant_id = r.tenant_id AND u.provider_message_id = r.resolution
             WHERE r.tenant_id = :tenant AND r.id = :id AND r.global_sync_pending = TRUE
            SQL, $parameters);
        if (false === $row) {
            return false;
        }
        try {
            if ('released' === $row['state']) {
                $this->global->release($tenant->getCode(), $id);
            } elseif ('settled' === $row['state'] && \is_string($row['recorded_at'])) {
                $this->global->settle($tenant->getCode(), $id, self::integer($row['billing_microtokens']), new DateTimeImmutable($row['recorded_at'], new DateTimeZone('UTC')));
            } else {
                return false;
            }
            $this->connection->executeStatement('UPDATE agent_token_reservations SET global_sync_pending = FALSE WHERE tenant_id = :tenant AND id = :id', $parameters);

            return true;
        } catch (Throwable) {
            // The local receipt is durable and the central hold is conservative.
            // Reconciliation retries are idempotent and need no second model call.
            $this->logger?->warning('AI global budget settlement pending', ['reservation_id' => $id->toRfc4122()]);

            return false;
        }
    }

    private function receiptPlan(mixed $raw): ?string
    {
        if (\is_string($raw)) {
            $snapshot = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (\is_array($snapshot) && \is_string($snapshot['plan'] ?? null)) {
                return $snapshot['plan'];
            }
        }

        return null;
    }

    private function receiptTariff(string $model, AgentLlmResponse $receipt, mixed $raw): UsageTariff
    {
        $prompt = $receipt->inputTokens + $receipt->cacheReadTokens + $receipt->cacheCreationTokens;
        if (\is_string($raw)) {
            $pricing = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $tier = $prompt > 100_000 ? 'long' : 'default';
            if (\is_array($pricing) && \is_array($pricing[$tier] ?? null)) {
                /** @var array<string, mixed> $snapshot */
                $snapshot = $pricing[$tier];

                return UsageTariff::fromSnapshot($snapshot);
            }
        }

        return $this->costs->tariff($model, $prompt);
    }

    private function lock(Tenant $tenant): void
    {
        new RlsTenantGuard($this->connection)->reassert($tenant);
        // tenant-safe: transaction advisory lock is keyed by the exact tenant id.
        $this->connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(:tenant, 0))', ['tenant' => $tenant->getId()->toRfc4122()]);
    }

    private function assertUserBudget(string $tenant, string $user, int $needed, DateTimeImmutable $now): void
    {
        $day = $now->setTime(0, 0)->format('Y-m-d H:i:s');
        // tenant-safe: explicit tenant and user predicates for paid usage and outstanding calls.
        $used = $this->connection->fetchOne(<<<'SQL'
            SELECT COALESCE((SELECT SUM(input_tokens + output_tokens + cache_read_tokens + cache_creation_tokens) FROM agent_usage_entries WHERE tenant_id = :tenant AND user_id = :user AND recorded_at >= :day), 0)
                   + COALESCE((SELECT SUM(reserved_provider_tokens) FROM agent_token_reservations WHERE tenant_id = :tenant AND user_id = :user AND (state = 'active' OR (state = 'uncertain' AND created_at >= :day))), 0)
            SQL, ['tenant' => $tenant, 'user' => $user, 'day' => $day]);
        if (self::integer($used) + $needed > self::USER_DAILY_PROVIDER_TOKENS) {
            throw AgentLimitExceededException::tokensPerDay(self::USER_DAILY_PROVIDER_TOKENS);
        }
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
