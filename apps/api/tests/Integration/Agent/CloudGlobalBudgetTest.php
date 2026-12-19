<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Domain\Exception\AgentLimitExceededException;
use App\Agent\Domain\Exception\AgentUnavailableException;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class CloudGlobalBudgetTest extends TestCase
{
    #[Test]
    public function sharesAtomicCapAcrossTenantInstancesAndReleasesOnlyConfirmedHolds(): void
    {
        $dsn = $_SERVER['METRICS_REDIS_DSN'] ?? $_ENV['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);
        $namespace = 'test:ai:'.Uuid::v7()->toRfc4122().':';
        $first = new CloudGlobalBudget($dsn, $namespace);
        $second = new CloudGlobalBudget($dsn, $namespace);
        $first->configure(1000, true);
        $first->setAllocation('tenant-one', 'starter', true, true, null, 'test', 'Fixture');
        $first->setAllocation('tenant-two', 'pro', true, true, null, 'test', 'Fixture');
        $one = Uuid::v7();
        $two = Uuid::v7();
        $first->reserve('tenant-one', $one, 700 * UsageTariff::TOKEN_SCALE);
        try {
            $second->reserve('tenant-two', $two, 400 * UsageTariff::TOKEN_SCALE);
            self::fail('A second tenant exceeded the platform budget.');
        } catch (AgentLimitExceededException $exception) {
            self::assertSame(429, $exception->getStatusCode());
        }
        $first->settle('tenant-one', $one, 200 * UsageTariff::TOKEN_SCALE, new DateTimeImmutable());
        $first->settle('tenant-one', $one, 200 * UsageTariff::TOKEN_SCALE, new DateTimeImmutable());
        $second->reserve('tenant-two', $two, 400 * UsageTariff::TOKEN_SCALE);
        self::assertSame(200 * UsageTariff::TOKEN_SCALE, $first->snapshot()['consumed_microtokens']);
        self::assertSame(400 * UsageTariff::TOKEN_SCALE, $first->snapshot()['reserved_microtokens']);
        $second->release('tenant-two', $two);
        $second->release('tenant-two', $two);
        self::assertSame(0, $first->snapshot()['reserved_microtokens']);
        $first->configure(1000, false);
        $this->expectException(AgentUnavailableException::class);
        $second->reserve('tenant-two', Uuid::v7(), UsageTariff::TOKEN_SCALE);
    }
}
