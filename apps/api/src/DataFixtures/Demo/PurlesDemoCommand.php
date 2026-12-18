<?php

declare(strict_types=1);

namespace App\DataFixtures\Demo;

use App\Shared\Application\TenantContext;
use App\Shared\Domain\Repository\TenantRepositoryInterface;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

#[AsCommand(name: 'pim:demo:purles', description: 'Build and validate the dedicated Purlés demo.')]
final class PurlesDemoCommand extends Command
{
    private const array STAGES = ['accounts', 'model', 'pilot', 'restore-pilot-trace', 'load', 'verify'];

    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly TenantScopeBinder $binder,
        private readonly TenantContext $context,
        private readonly Connection $connection,
        private readonly PurlesAccounts $accounts,
        private readonly PurlesModelSeeder $model,
        private readonly PurlesCatalogSeeder $catalog,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('stage', InputArgument::REQUIRED, 'accounts, model, pilot, restore-pilot-trace, load or verify')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Dedicated tenant code')
            ->addOption('input', null, InputOption::VALUE_REQUIRED, 'Directory containing model.json, katalog.json and media/')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate without writing data or media');
    }

    /** Allow only the named hosted demo or its dedicated self-hosted reproduction. */
    public static function allowsScope(string $requestedCode, string|false $instanceCode): bool
    {
        return $requestedCode === $instanceCode && \in_array($requestedCode, ['purles', 'purles-demo'], true);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stage = $input->getArgument('stage');
        $tenantCode = $input->getOption('tenant');
        if (
            !\in_array($stage, self::STAGES, true)
            || !\is_string($tenantCode)
            || !self::allowsScope($tenantCode, getenv('TENANT_CODE'))
            || $this->binder->isBound()
        ) {
            $output->writeln('<error>Podaj etap i zgodny kod dedykowanej instancji Purlés.</error>', OutputInterface::VERBOSITY_QUIET);

            return self::INVALID;
        }

        $dryRun = true === $input->getOption('dry-run');
        $locked = false;
        try {
            // tenant-safe: infrastructure (instance-wide tenant registry assertion before binding; no tenant catalog data).
            // The tenant registry itself is instance-scoped. Refuse even a valid
            // Purlés code on a database with more tenants or owner privileges.
            if ([$tenantCode] !== $this->connection->fetchFirstColumn('SELECT code FROM tenants')) {
                throw new RuntimeException('Baza musi zawierać wyłącznie wskazanego tenanta.');
            }
            $tenant = $this->tenants->findByCode($tenantCode)
                ?? throw new RuntimeException('Wskazany tenant nie istnieje.');

            $this->binder->bind($tenant);
            // tenant-safe: infrastructure (inspect connection scope and RLS state; no business rows).
            $databaseScope = $this->connection->fetchAssociative(<<<'SQL'
                SELECT current_setting('app.current_tenant', true) AS tenant,
                       current_setting('app.is_super_admin', true) AS elevated,
                       CASE WHEN row_security_active('objects') THEN 1 ELSE 0 END AS rls
                SQL);
            if (
                false === $databaseScope
                || $databaseScope['tenant'] !== $tenant->getId()->toRfc4122()
                || 'false' !== $databaseScope['elevated']
                || !\in_array($databaseScope['rls'], [1, '1'], true)
                || $this->context->get() !== $tenant
            ) {
                throw new RuntimeException('Kontekst PHP, rola bazy i RLS muszą wskazywać dedykowanego tenanta.');
            }

            if (!$dryRun && 'verify' !== $stage) {
                // tenant-safe: infrastructure (session advisory lock; no tenant rows read or written).
                $lockResult = $this->connection->fetchOne(
                    "SELECT CASE WHEN pg_try_advisory_lock(hashtext('pim:demo:purles')) THEN 1 ELSE 0 END",
                );
                $locked = \in_array($lockResult, [1, '1'], true);
                if (!$locked) {
                    throw new RuntimeException('Inny przebieg importu Purlés jest w toku.');
                }
            }

            $stats = match ($stage) {
                'accounts' => $this->prepareAccounts($tenant, $dryRun),
                default => $this->runStage($stage, $input, $tenant, $dryRun),
            };
            $output->writeln(json_encode(['tenant' => $tenantCode, 'stage' => $stage, 'dryRun' => $dryRun, ...$stats], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return [] === ($stats['differences'] ?? []) && [] === ($stats['conflicts'] ?? [])
                ? self::SUCCESS
                : self::FAILURE;
        } finally {
            try {
                if ($locked) {
                    // tenant-safe: infrastructure (release the session advisory lock).
                    $this->connection->executeQuery("SELECT pg_advisory_unlock(hashtext('pim:demo:purles'))")->free();
                }
            } finally {
                $this->binder->release();
            }
        }
    }

    /** @return array<string, mixed> */
    private function prepareAccounts(Tenant $tenant, bool $dryRun): array
    {
        if (!$dryRun) {
            $this->accounts->seed($tenant);
        }

        return ['accounts' => ['operator@purles.example', 'demo@purles.example']];
    }

    /** @return array<string, mixed> */
    private function runStage(string $stage, InputInterface $input, Tenant $tenant, bool $dryRun): array
    {
        $directory = $input->getOption('input');
        if (!\is_string($directory) || '' === $directory) {
            throw new RuntimeException('Wskaż katalog paczki za pomocą --input.');
        }

        $package = PurlesPackage::fromDirectory($directory);
        $differences = $package->controlDifferences();
        if ([] !== $differences) {
            return ['input' => $package->counts, 'differences' => $differences];
        }

        if ('model' === $stage) {
            if (!$dryRun) {
                $this->model->seed($tenant, $package);
            }

            return ['input' => $package->counts];
        }

        $this->model->assertModel($tenant, $package);
        if ('restore-pilot-trace' === $stage) {
            return ['pilotNameTraceRestored' => $this->catalog->restorePilotNameTrace($tenant, $package, $dryRun)];
        }
        $ids = 'pilot' === $stage ? $package->pilotIds() : array_keys($package->products);

        return ['input' => $package->counts, ...('verify' === $stage
            ? $this->catalog->verify($tenant, $package)
            : $this->catalog->load($tenant, $package, $ids, $dryRun))];
    }
}
