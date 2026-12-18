<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\AiTokenReservationService;
use App\Agent\Presentation\Command\AiReservationReconcileCommand;
use App\Agent\Presentation\Command\AiTokenQuotaCommand;
use App\Identity\Contracts\Byok\AgentModel;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\ResetDatabase;

final class AiBillingCommandsTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function operatorCanChangeInspectAndResetPlanQuotaWithReason(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('quota-command', 'Quota command');
        $em->persist($tenant);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $quotas = self::getContainer()->get(AiTokenQuotaService::class);
        $tester = new CommandTester(new AiTokenQuotaCommand($em, $binder, $quotas));
        self::assertSame(Command::FAILURE, $tester->execute(['tenant' => 'does-not-exist']));
        self::assertSame(Command::SUCCESS, $tester->execute(['tenant' => 'quota-command']));
        self::assertStringContainsString('9000000', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['tenant' => 'quota-command', '--monthly' => '1000']));
        self::assertSame(Command::INVALID, $tester->execute(['tenant' => 'quota-command', '--monthly' => '1000', '--reset' => true, '--reason' => 'Invalid']));
        self::assertSame(Command::INVALID, $tester->execute(['tenant' => 'quota-command', '--monthly' => '1000', '--daily' => 'abc', '--weekly' => '500', '--reason' => 'Invalid']));
        self::assertSame(Command::SUCCESS, $tester->execute(['tenant' => 'quota-command', '--monthly' => '1000', '--daily' => '100', '--weekly' => '500', '--reason' => 'Verified allowance']));
        self::assertSame(1000, $quotas->limits($tenant)->monthly);
        self::assertSame(Command::SUCCESS, $tester->execute(['tenant' => 'quota-command', '--reset' => true, '--reason' => 'Return to subscription']));
        self::assertSame(9000000, $quotas->limits($tenant)->monthly);
    }

    #[Test]
    public function reconciliationRequiresEvidenceAndDoesNotCallTheProviderAgain(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('reconcile-command', 'Reconcile command');
        $em->persist($tenant);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $reservations = self::getContainer()->get(AiTokenReservationService::class);
        $quotas = self::getContainer()->get(AiTokenQuotaService::class);
        $tester = new CommandTester(new AiReservationReconcileCommand($em, $binder, $reservations));
        self::assertSame(Command::FAILURE, $tester->execute(['tenant' => 'unknown']));
        self::assertSame(Command::SUCCESS, $tester->execute(['tenant' => 'reconcile-command']));
        self::assertSame(Command::INVALID, $tester->execute(['tenant' => 'reconcile-command', '--release' => 'bad', '--charged' => 'bad']));
        self::assertSame(Command::INVALID, $tester->execute(['tenant' => 'reconcile-command', '--release' => 'bad']));
        $first = $reservations->reserve($tenant, AgentModel::SONNET, 100, 10, 'cloud', null);
        $reservations->fail($tenant, $first, false);
        $release = ['tenant' => 'reconcile-command', '--release' => $first->toRfc4122(), '--reason' => 'Confirmed uncharged'];
        self::assertSame(Command::SUCCESS, $tester->execute($release));
        self::assertSame(Command::FAILURE, $tester->execute($release));
        $second = $reservations->reserve($tenant, AgentModel::SONNET, 100, 10, 'cloud', null);
        $reservations->fail($tenant, $second, false);
        $verified = ['tenant' => 'reconcile-command', '--charged' => $second->toRfc4122(), '--provider-message' => 'reconciled-command', '--input' => '20', '--output' => '5', '--reason' => 'Verified provider report'];
        self::assertSame(Command::INVALID, $tester->execute(['tenant' => 'reconcile-command', '--charged' => $second->toRfc4122()]));
        self::assertSame(Command::INVALID, $tester->execute(array_replace($verified, ['--input' => '-1'])));
        self::assertSame(Command::SUCCESS, $tester->execute($verified));
        self::assertSame(Command::FAILURE, $tester->execute($verified));
        self::assertSame(45 * UsageTariff::TOKEN_SCALE, $quotas->snapshot($tenant)->day->consumedMicrotokens);
        self::assertSame(0, $quotas->snapshot($tenant)->day->reservedMicrotokens);
    }
}
