<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\AiQuotaAlertService;
use App\Agent\Application\Cost\AiUsageReportService;
use App\Agent\Application\Cost\CloudAiFunding;
use App\Agent\Application\Cost\UsageAttribution;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Infrastructure\Billing\AiTokenPackages;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Agent\Infrastructure\Billing\UsageLedger;
use App\Identity\Contracts\Byok\AgentModel;
use App\Identity\Contracts\Policy\PermissionGranteesInterface;
use App\Notification\Contracts\NotifierPort;
use App\Shared\Application\TenantContext;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\ResetDatabase;

final class AiUsageReportTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function reportSeparatesFundingAndAlertsDoNotRepeatOnRefresh(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('usage-report', 'Usage report');
        $other = new Tenant('usage-other', 'Other');
        $em->persist($tenant);
        $em->persist($other);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $quota = self::getContainer()->get(AiTokenQuotaService::class);
        $quota->changeLimits($tenant, new AiTokenLimits(100, 100, 100), 'Test');
        $ledger = self::getContainer()->get(UsageLedger::class);
        $runId = Uuid::v7();
        $actor = new UsageAttribution(Uuid::v7(), 'bulk.seo', $runId);
        $grantees = $this->createStub(PermissionGranteesInterface::class);
        $grantees->method('userIdsWithPermission')->willReturn([$actor->userId]);
        $notifier = $this->createMock(NotifierPort::class);
        $thresholds = [];
        $notifier->expects(self::exactly(6))->method('notifyUsers')->with([$actor->userId], 'ai.quota_threshold', self::anything())->willReturnCallback(static function (array $users, string $type, ?array $payload) use (&$thresholds): void {
            $thresholds[] = $payload['threshold'] ?? null;
        });
        $alerts = new AiQuotaAlertService($em->getConnection(), $quota, self::getContainer()->get(TenantContext::class), $grantees, $notifier);
        $reporter = new AiUsageReportService($em->getConnection(), $quota, new CloudAiFunding($quota, 'usage-report', true, 'sk-ant-fake'), $alerts, new NullLogger(), new AiTokenPackages($em->getConnection(), new CloudGlobalBudget('')), new CloudGlobalBudget(''));
        $ledger->record($tenant, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], 80, 0, providerMessageId: 'cloud-80'), $actor, 'cloud');
        $alerts->evaluate($tenant);
        $alerts->evaluate($tenant);
        $ledger->record($tenant, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], 15, 0, providerMessageId: 'cloud-15'), $actor, 'cloud');
        $ledger->record($tenant, AgentModel::SONNET, new AgentLlmResponse('end_turn', [], 1000, 0, providerMessageId: 'byok-1000'), $actor, 'byok');
        $report = $reporter->report($tenant);
        $reporter->report($tenant);
        self::assertSame([80, 80, 80, 95, 95, 95], $thresholds);
        self::assertSame('cloud', $report['funding']);
        self::assertSame(95, $report['windows']['day']['consumed_tokens']);
        self::assertSame(5, $report['windows']['month']['remaining_tokens']);
        self::assertCount(3, $report['history']);
        self::assertSame(1095, $reporter->runTokens($tenant, [$runId->toRfc4122()])[$runId->toRfc4122()]);
        $binder->bind($other);
        $empty = $reporter->report($other);
        self::assertSame('byok', $empty['funding']);
        self::assertSame([], $empty['history']);
        self::assertNull($empty['windows']['month']['limit_tokens']);
        $binder->release();
    }
}
