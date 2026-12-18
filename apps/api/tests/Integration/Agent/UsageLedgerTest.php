<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\UsageAttribution;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Domain\Entity\AgentUsageEntry;
use App\Agent\Infrastructure\Billing\UsageLedger;
use App\Identity\Contracts\Byok\AgentModel;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\ResetDatabase;

final class UsageLedgerTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function recordsOneEntryPerProviderResponseWithExactPriceAndAttribution(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('ledger', 'Ledger');
        $other = new Tenant('ledger-other', 'Other ledger');
        $em->persist($tenant);
        $em->persist($other);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $ledger = self::getContainer()->get(UsageLedger::class);
        $actor = new UsageAttribution(Uuid::v7(), 'bulk.generate_seo', Uuid::v7());
        $response = new AgentLlmResponse('end_turn', [], 1, 2, 3, 4, providerMessageId: 'message-unique');

        $ledger->record($tenant, AgentModel::SONNET, $response, $actor);
        $ledger->record($tenant, AgentModel::SONNET, $response, $actor);
        $repo = $em->getRepository(AgentUsageEntry::class);
        $entries = $repo->findAll();
        self::assertCount(1, $entries);
        $entry = $entries[0];
        self::assertSame(16_150_000, $entry->billingMicrotokens);
        self::assertSame(32_300_000, $entry->costPicoUsd);
        self::assertSame(['input' => 2_000_000, 'output' => 10_000_000, 'cache_read' => 100_000, 'cache_creation' => 2_500_000], $entry->rates);
        self::assertSame('byok', $entry->funding);
        self::assertSame('bulk.generate_seo', $entry->operation);
        self::assertSame($actor->userId->toRfc4122(), $entry->userId?->toRfc4122());
        self::assertSame($actor->runId?->toRfc4122(), $entry->runId?->toRfc4122());

        $binder->bind($other);
        $em->clear();
        self::assertSame([], $repo->findAll());
        $binder->release();
    }
}
