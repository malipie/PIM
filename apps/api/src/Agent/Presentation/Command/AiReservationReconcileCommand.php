<?php

declare(strict_types=1);

namespace App\Agent\Presentation\Command;

use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Infrastructure\Billing\AiTokenReservationService;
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
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'pim:agent:reconcile', description: 'Retry global AI settlements or release a verified uncharged reservation.')]
final class AiReservationReconcileCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantScopeBinder $binder,
        private readonly AiTokenReservationService $reservations,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('tenant', InputArgument::REQUIRED, 'Tenant code');
        $this->addOption('release', null, InputOption::VALUE_REQUIRED, 'Reservation UUID verified to have incurred no provider charge');
        $this->addOption('charged', null, InputOption::VALUE_REQUIRED, 'Reservation UUID with verified provider usage');
        $this->addOption('provider-message', null, InputOption::VALUE_REQUIRED, 'Verified provider response ID');
        $this->addOption('input', null, InputOption::VALUE_REQUIRED, 'Confirmed input token count');
        $this->addOption('output', null, InputOption::VALUE_REQUIRED, 'Confirmed output token count');
        $this->addOption('cache-read', null, InputOption::VALUE_REQUIRED, 'Confirmed cache read tokens', '0');
        $this->addOption('cache-write', null, InputOption::VALUE_REQUIRED, 'Confirmed cache write tokens', '0');
        $this->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Evidence or reason for release');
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
            $release = $input->getOption('release');
            $charged = $input->getOption('charged');
            if (null !== $release && null !== $charged) {
                $io->error('Specify either --release or --charged.');

                return Command::INVALID;
            }
            if (null !== $release) {
                $reason = $input->getOption('reason');
                if (!Uuid::isValid($release) || !\is_string($reason) || '' === trim($reason)) {
                    $io->error('Releasing a reservation requires a valid UUID and --reason.');

                    return Command::INVALID;
                }
                if (!$this->reservations->releaseConfirmedUncharged($tenant, Uuid::fromString($release), $reason)) {
                    $io->error('No matching uncertain or expired reservation was found.');

                    return Command::FAILURE;
                }
                $io->success('Verified uncharged reservation released locally.');
            }
            if (null !== $charged) {
                $reason = $input->getOption('reason');
                $provider = $input->getOption('provider-message');
                if (!Uuid::isValid($charged) || !\is_string($reason) || '' === trim($reason) || !\is_string($provider) || '' === trim($provider)) {
                    throw new InvalidArgumentException('Provide a reservation UUID, provider-message ID and reason.');
                }
                $receipt = new AgentLlmResponse('end_turn', [], self::number($input->getOption('input')), self::number($input->getOption('output')), self::number($input->getOption('cache-read')), self::number($input->getOption('cache-write')), providerMessageId: $provider);
                if (!$this->reservations->reconcileCharged($tenant, Uuid::fromString($charged), $receipt, $reason)) {
                    $io->error('No matching uncertain or expired reservation was found.');

                    return Command::FAILURE;
                }
                $io->success('Verified provider usage reconciled.');
            }
            $io->success(\sprintf('%d pending global settlements synchronized.', $this->reservations->syncPending($tenant)));
        } catch (InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        } finally {
            $this->binder->release();
        }

        return Command::SUCCESS;
    }

    private static function number(mixed $value): int
    {
        if (!\is_string($value) || !ctype_digit($value) || (int) $value > 1_000_000) {
            throw new InvalidArgumentException('Supply validated nonnegative token counts.');
        }

        return (int) $value;
    }
}
