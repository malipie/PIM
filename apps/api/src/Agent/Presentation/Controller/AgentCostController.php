<?php

declare(strict_types=1);

namespace App\Agent\Presentation\Controller;

use App\Agent\Application\Cost\AgentCostAggregator;
use App\Agent\Application\Cost\AiUsageReportService;
use App\Identity\Contracts\Attribute\RequiresPermission;
use App\Shared\Application\TenantContext;
use App\Shared\Domain\Tenant;
use LogicException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Tenant AI allowance, rolling limits and usage history in billing tokens. */
final readonly class AgentCostController
{
    public function __construct(
        private AiUsageReportService $usage,
        private AgentCostAggregator $legacyMetrics,
        private TenantContext $tenantContext,
    ) {
    }

    #[Route('/api/agent/cost', name: 'pim_agent_cost', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[RequiresPermission(module: 'settings', action: 'tenant.manage')]
    public function report(Request $request): JsonResponse|Response
    {
        $tenant = $this->tenantContext->get();
        if (!$tenant instanceof Tenant) {
            throw new LogicException('AI usage report requires a tenant.');
        }
        $report = $this->usage->report($tenant);
        if ('prometheus' === $request->query->get('format')) {
            $legacy = $this->legacyMetrics->report();
            /** @var array<string, array{consumed_tokens: int, reserved_tokens: int}> $windows */
            $windows = $report['windows'];
            $body = <<<METRICS
                # HELP agent_ai_tokens_month AI billing tokens consumed this UTC month.
                # TYPE agent_ai_tokens_month gauge
                agent_ai_tokens_month {$windows['month']['consumed_tokens']}
                # HELP agent_ai_tokens_24h AI billing tokens consumed in the last 24 hours.
                # TYPE agent_ai_tokens_24h gauge
                agent_ai_tokens_24h {$windows['day']['consumed_tokens']}
                # HELP agent_ai_tokens_reserved AI billing tokens reserved this UTC month.
                # TYPE agent_ai_tokens_reserved gauge
                agent_ai_tokens_reserved {$windows['month']['reserved_tokens']}
                # TYPE agent_runs_today gauge
                agent_runs_today {$legacy->runsToday}
                # TYPE agent_tokens_today gauge
                agent_tokens_today {$legacy->tokensToday}
                # TYPE agent_tokens_month gauge
                agent_tokens_month {$legacy->tokensMonth}
                # TYPE agent_llm_calls_today gauge
                agent_llm_calls_today {$legacy->llmCallsToday}
                # TYPE agent_cache_read_tokens_today gauge
                agent_cache_read_tokens_today {$legacy->cacheReadTokensToday}
                # TYPE agent_cache_creation_tokens_today gauge
                agent_cache_creation_tokens_today {$legacy->cacheCreationTokensToday}
                # TYPE agent_queue_delay_ms_today gauge
                agent_queue_delay_ms_today {$legacy->avgQueueDelayMsToday}
                # TYPE agent_llm_duration_ms_today gauge
                agent_llm_duration_ms_today {$legacy->avgLlmDurationMsToday}
                # TYPE agent_llm_ttft_ms_today gauge
                agent_llm_ttft_ms_today {$legacy->avgLlmTtftMsToday}
                METRICS;

            return new Response($body, Response::HTTP_OK, ['content-type' => 'text/plain; version=0.0.4']);
        }

        return new JsonResponse($report);
    }
}
