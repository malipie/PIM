<?php

declare(strict_types=1);

namespace App\Agent\Presentation\Command;

use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use const DATE_ATOM;

#[AsCommand(name: 'pim:agent:quota', description: 'Inspect or set an audited AI token quota for a tenant.')]
final class AiTokenQuotaCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantScopeBinder $binder,
        private readonly AiTokenQuotaService $quotas,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('tenant', InputArgument::REQUIRED, 'Tenant code');
        $this->addOption('monthly', null, InputOption::VALUE_REQUIRED, 'Monthly billing tokens');
        $this->addOption('daily', null, InputOption::VALUE_REQUIRED, 'Rolling 24h billing tokens');
        $this->addOption('weekly', null, InputOption::VALUE_REQUIRED, 'Rolling 7-day billing tokens');
        $this->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason for quota changes');
        $this->addOption('reset', null, InputOption::VALUE_NONE, 'Return to the plan limits');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tenant = $this->em->getRepository(Tenant::class)->findOneBy(['code' => $input->getArgument('tenant')]);
        if (!$tenant instanceof Tenant) {
            $io->error('Tenant not found.');

            return Command::FAILURE;
        }

        $this->binder->bind($tenant);
        try {
            $monthly = $input->getOption('monthly');
            $daily = $input->getOption('daily');
            $weekly = $input->getOption('weekly');
            $reset = true === $input->getOption('reset');
            $hasValues = null !== $monthly || null !== $daily || null !== $weekly;
            if ($reset || $hasValues) {
                $reason = $input->getOption('reason');
                if (!\is_string($reason) || '' === trim($reason)) {
                    throw new InvalidArgumentException('Provide --reason for every quota change.');
                }
                if ($reset && $hasValues) {
                    throw new InvalidArgumentException('Use --reset or provide all three limits.');
                }
                $limits = $reset ? null : new AiTokenLimits(self::parse($monthly), self::parse($daily), self::parse($weekly));
                $this->quotas->changeLimits($tenant, $limits, $reason);
            }
            $budget = $this->quotas->snapshot($tenant);
            $io->table(['Window', 'Limit (tokens)', 'Consumed (microtokens)', 'Next renewal (UTC)'], [
                ['Month', $budget->month->limit, $budget->month->consumedMicrotokens, $budget->month->renewsAt?->format(DATE_ATOM)],
                ['24h', $budget->day->limit, $budget->day->consumedMicrotokens, $budget->day->renewsAt?->format(DATE_ATOM)],
                ['7 days', $budget->week->limit, $budget->week->consumedMicrotokens, $budget->week->renewsAt?->format(DATE_ATOM)],
            ]);
        } catch (InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        } finally {
            $this->binder->release();
        }

        return Command::SUCCESS;
    }

    private static function parse(mixed $value): int
    {
        if (!\is_string($value) || !ctype_digit($value) || (int) $value > 1_000_000_000) {
            throw new InvalidArgumentException('Supply all limits as nonnegative whole tokens (at most one billion each).');
        }

        return (int) $value;
    }
}
