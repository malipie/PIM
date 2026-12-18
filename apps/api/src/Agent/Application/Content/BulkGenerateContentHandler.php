<?php

declare(strict_types=1);

namespace App\Agent\Application\Content;

use App\Agent\Application\AgentFeatureGuard;
use App\Agent\Application\Tool\AgentToolContext;
use App\Agent\Application\Tool\AgentToolInterface;
use App\Agent\Domain\AgentRunStatus;
use App\Agent\Domain\Entity\AgentRun;
use App\Agent\Domain\Exception\AgentLimitExceededException;
use App\Agent\Domain\Exception\AgentUnavailableException;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/** Every completed product and its checkpoint commit together before the next LLM call. */
#[AsMessageHandler]
final readonly class BulkGenerateContentHandler
{
    /** @var array<string, AgentToolInterface> */
    private array $tools;

    /** @param iterable<AgentToolInterface> $tools */
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[AutowireIterator('agent.tool')]
        iterable $tools,
        private AgentFeatureGuard $guard,
        private int $batchSize = 10,
        private ?MessageBusInterface $resumeBus = null,
        private bool $scheduleDelayed = true,
    ) {
        $indexed = [];
        foreach ($tools as $tool) {
            $indexed[$tool->name()] = $tool;
        }
        $this->tools = $indexed;
    }

    public function __invoke(BulkGenerateContentMessage $message): void
    {
        // Direct integration callers can execute the entire job; asynchronous
        // delivery yields after a bounded number of committed products.
        $chunk = null === $this->resumeBus ? \count($message->productIds) + 1 : $this->batchSize;
        for ($i = 0; $i < $chunk; ++$i) {
            $outcome = $this->entityManager->wrapInTransaction(fn (): string|DateTimeImmutable => $this->processOne($message));
            $this->entityManager->clear();
            if ($outcome instanceof DateTimeImmutable) {
                if ($this->scheduleDelayed) {
                    $delay = min(3_600_000, max(60_000, ($outcome->getTimestamp() - time()) * 1000));
                    $this->resumeBus?->dispatch($message, [new DelayStamp($delay)]);
                }

                return;
            }
            if ('done' === $outcome) {
                return;
            }
        }
        $this->resumeBus?->dispatch($message);
    }

    private function processOne(BulkGenerateContentMessage $message): string|DateTimeImmutable
    {
        $run = $this->entityManager->find(AgentRun::class, $message->runId, LockMode::PESSIMISTIC_WRITE);
        if (!$run instanceof AgentRun || $run->getStatus()->isTerminal() || \in_array($run->getStatus(), [AgentRunStatus::AwaitingApproval, AgentRunStatus::AwaitingInput], true)) {
            return 'done';
        }
        $tenant = $run->getTenant();
        if (!$tenant instanceof Tenant || !$tenant->getId()->equals($message->tenantId)) {
            return 'done';
        }
        $run->initializeBulk($message->batchId, \count($message->productIds));
        $run->resumeBulk();
        $tool = $this->tools[$message->toolName] ?? null;
        if (null === $tool) {
            $run->markError(\sprintf('Unknown content tool "%s".', $message->toolName));

            return 'done';
        }
        try {
            $this->guard->assertEnabled($tenant);
        } catch (AgentUnavailableException $unavailable) {
            if ('cloud_unavailable' === $this->guard->unavailabilityReason($tenant)) {
                $retry = new DateTimeImmutable('+5 minutes');
                $run->pauseForBudget($retry, $unavailable->getMessage());

                return $retry;
            }
            $run->markError($unavailable->getMessage());

            return 'done';
        }
        $productId = $message->productIds[$run->getBulkProcessed()] ?? null;
        if (null === $productId) {
            $this->finish($run, $message);

            return 'done';
        }
        $context = new AgentToolContext($run->getUserId(), $tenant, $run->getContext(), $run->getId(), bulk: true);
        try {
            $result = $tool->execute($this->arguments($message, $productId), $context);
        } catch (AgentLimitExceededException $limit) {
            $run = $this->reloadIfDetached($run);
            if (null !== $limit->retryAt) {
                $run->pauseForBudget($limit->retryAt, $limit->getMessage());

                return $limit->retryAt;
            }
            $result = ['status' => 'error'];
        } catch (AgentUnavailableException $unavailable) {
            $run = $this->reloadIfDetached($run);
            if ($unavailable->retryable) {
                $retry = new DateTimeImmutable('+5 minutes');
                $run->pauseForBudget($retry, $unavailable->getMessage());

                return $retry;
            }
            // Funding or provider rejection cannot be fixed by skipping hundreds of products.
            $run->markError($unavailable->getMessage());

            return 'done';
        } catch (Throwable) {
            $result = ['status' => 'error'];
        }
        // PendingChangesService flushes then clears the identity map. The
        // DB transaction still owns the run lock; reload before checkpointing.
        $run = $this->reloadIfDetached($run);
        $usage = $result['llm_usage'] ?? null;
        if (\is_array($usage)) {
            $run->addUsage(
                \is_int($usage['input_tokens'] ?? null) ? $usage['input_tokens'] : 0,
                \is_int($usage['output_tokens'] ?? null) ? $usage['output_tokens'] : 0,
                \is_string($usage['cost_usd'] ?? null) && is_numeric($usage['cost_usd']) ? $usage['cost_usd'] : '0',
            );
        }
        $run->recordBulkProduct(($result['status'] ?? null) === 'materialized');
        if ($run->getBulkProcessed() >= \count($message->productIds)) {
            $this->finish($run, $message);

            return 'done';
        }

        return 'continue';
    }

    private function reloadIfDetached(AgentRun $run): AgentRun
    {
        if ($this->entityManager->contains($run)) {
            return $run;
        }
        $managed = $this->entityManager->find(AgentRun::class, $run->getId(), LockMode::PESSIMISTIC_WRITE);
        if (!$managed instanceof AgentRun) {
            throw new LogicException('Bulk AI run disappeared during its transaction.');
        }

        return $managed;
    }

    private function finish(AgentRun $run, BulkGenerateContentMessage $message): void
    {
        $affected = $run->getAffectedCount() ?? 0;
        if ($affected > 0) {
            $run->markAwaitingApproval($message->batchId, $affected);
        } else {
            $run->markAwaitingInput();
        }
    }

    /** @return array<string, mixed> */
    private function arguments(BulkGenerateContentMessage $message, string $productId): array
    {
        $arguments = [
            'product_id' => $productId,
            'pending_change_batch_id' => $message->batchId->toRfc4122(),
        ];
        if (null !== $message->recipeId) {
            $arguments['recipe_id'] = $message->recipeId;
        }
        if (null !== $message->locale) {
            $arguments['locale'] = $message->locale;
        }
        if (null !== $message->channel) {
            $arguments['channel'] = $message->channel;
        }

        return $arguments;
    }
}
