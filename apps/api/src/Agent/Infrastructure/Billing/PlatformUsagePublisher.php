<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Billing;

use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Doctrine\RlsTenantGuard;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

/** A durable local receipt is the outbox for idempotent platform aggregation. */
final readonly class PlatformUsagePublisher
{
    public function __construct(
        private Connection $connection,
        private CloudGlobalBudget $global,
        private LoggerInterface $logger,
    ) {
    }

    public function syncTenant(Tenant $tenant): int
    {
        if (!$this->global->configured()) {
            return 0;
        }
        $count = 0;
        try {
            new RlsTenantGuard($this->connection)->reassert($tenant);
            $parameters = ['tenant' => $tenant->getId()->toRfc4122()];
            // tenant-safe: the local outbox reads only the bound tenant's provider receipts.
            $entries = $this->connection->fetchAllAssociative(<<<'SQL'
                SELECT id::text, plan_snapshot, funding, model, recorded_at, billing_microtokens, cost_pico_usd,
                       input_tokens, output_tokens, cache_read_tokens, cache_creation_tokens
                  FROM agent_usage_entries
                 WHERE tenant_id = :tenant AND platform_sync_pending = TRUE ORDER BY recorded_at, id LIMIT 100
                SQL, $parameters);
            foreach ($entries as $entry) {
                if (!\is_string($entry['id']) || !\is_string($entry['recorded_at']) || !\is_string($entry['plan_snapshot']) || !\is_string($entry['funding']) || !\is_string($entry['model'])) {
                    continue;
                }
                $month = new DateTimeImmutable($entry['recorded_at'], new DateTimeZone('UTC'))->format('Y-m');
                $this->global->publishUsage($entry['id'], $month, ['tenant' => $tenant->getCode(), 'plan' => $entry['plan_snapshot'], 'funding' => $entry['funding'], 'model' => $entry['model']], [
                    'calls' => 1,
                    'billing_microtokens' => self::integer($entry['billing_microtokens']),
                    'cost_pico_usd' => self::integer($entry['cost_pico_usd']),
                    'input_tokens' => self::integer($entry['input_tokens']),
                    'output_tokens' => self::integer($entry['output_tokens']),
                    'cache_read_tokens' => self::integer($entry['cache_read_tokens']),
                    'cache_creation_tokens' => self::integer($entry['cache_creation_tokens']),
                ]);
                $this->connection->executeStatement('UPDATE agent_usage_entries SET platform_sync_pending = FALSE WHERE tenant_id = :tenant AND id = :id', $parameters + ['id' => $entry['id']]);
                ++$count;
            }
        } catch (Throwable) {
            $this->logger->warning('AI usage synchronization deferred.', ['tenant_code' => $tenant->getCode()]);
        }

        return $count;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
