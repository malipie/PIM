<?php

declare(strict_types=1);

namespace App\Agent\Application\Cost;

use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Identity\Contracts\Policy\PlatformTenantDirectoryInterface;

/** Internal, platform-only aggregation. Currency fields must never appear in tenant APIs. */
final readonly class PlatformAiReportService
{
    public function __construct(private CloudGlobalBudget $global, private PlatformTenantDirectoryInterface $directory)
    {
    }

    /** @return array<string, mixed> */
    public function report(string $month): array
    {
        $data = ['configured' => $this->global->configured(), 'month' => $month, 'budget' => null, 'rows' => [], 'tenants' => [], 'tariffs' => [], 'audit' => []];
        if (!$this->global->configured()) {
            return $data;
        }
        $budget = $this->global->snapshot();
        $rows = $this->global->reportMonth($month);
        $revenue = $this->global->revenue($month);
        $reserved = $this->global->reservedByTenant();
        $spend = [];
        $customers = [];
        foreach ($rows as $row) {
            $code = \is_string($row['tenant'] ?? null) ? $row['tenant'] : '';
            $cost = self::integer($row['cost_pico_usd'] ?? null);
            if ('cloud' === ($row['funding'] ?? null)) {
                $spend[$code] = ($spend[$code] ?? 0) + $cost;
            }
            $row['billing_tokens'] = UsageTariff::wholeTokens(self::integer($row['billing_microtokens'] ?? null));
            $row['provider_cost_usd'] = self::usd($cost);
            unset($row['billing_microtokens'], $row['cost_pico_usd']);
            $customers[] = $row;
        }
        $tenants = [];
        $operator = $this->directory->operatorId()->toRfc4122();
        foreach ($this->directory->listTenants() as $tenant) {
            $code = $tenant->getCode();
            $this->global->syncTenantPlan($code, $tenant->getPlan(), $tenant->isActive(), $operator, $tenant->getId()->toRfc4122());
            $income = isset($revenue[$code]) ? self::integer($revenue[$code]) : null;
            $cost = $spend[$code] ?? 0;
            $tenants[] = [
                'code' => $code,
                'name' => $tenant->getName(),
                'plan' => $tenant->getPlan(),
                'active' => $tenant->isActive(),
                'allocation' => $this->global->allocation($code),
                'cloud_cost_usd' => self::usd($cost),
                'revenue_usd' => null !== $income ? self::usd($income) : null,
                'profit_usd' => null !== $income ? self::usd($income - $cost) : null,
                'reserved_tokens' => UsageTariff::wholeTokens($reserved[$code] ?? 0),
                'package_requests' => array_values($this->global->packageRequests($code)),
                'package_grants' => array_values($this->global->packageGrants($code)),
            ];
        }
        $total = $budget['consumed_microtokens'] + $budget['reserved_microtokens'];
        $percent = $budget['limit_microtokens'] > 0 ? round($total / $budget['limit_microtokens'] * 100, 1) : 0;
        $data['budget'] = [
            'enabled' => $budget['enabled'],
            'limit_tokens' => UsageTariff::wholeTokens($budget['limit_microtokens']),
            'consumed_tokens' => UsageTariff::wholeTokens($budget['consumed_microtokens']),
            'reserved_tokens' => UsageTariff::wholeTokens($budget['reserved_microtokens']),
            'remaining_tokens' => intdiv(max(0, $budget['limit_microtokens'] - $total), UsageTariff::TOKEN_SCALE),
            'percent' => $percent,
        ];
        $data['rows'] = $customers;
        $data['tenants'] = $tenants;
        $tariffs = [];
        foreach ($this->global->tariffs() as $name => $raw) {
            $snapshot = json_decode($raw, true);
            if (!\is_array($snapshot)) {
                continue;
            }
            $tariffs[$name] = [
                'version' => $snapshot['version'] ?? null,
                'input' => self::integer($snapshot['input'] ?? null) / 1_000_000,
                'output' => self::integer($snapshot['output'] ?? null) / 1_000_000,
                'cache_read' => self::integer($snapshot['cache_read'] ?? null) / 1_000_000,
                'cache_creation' => self::integer($snapshot['cache_creation'] ?? null) / 1_000_000,
            ];
        }
        $data['tariffs'] = $tariffs;
        $data['audit'] = $this->global->audit();

        return $data;
    }

    private static function usd(int $picoUsd): string
    {
        return number_format($picoUsd / 1_000_000_000_000, 6, '.', '');
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
