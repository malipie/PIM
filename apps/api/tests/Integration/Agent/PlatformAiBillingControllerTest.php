<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\PlatformAiReportService;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Agent\Presentation\Controller\PlatformAiBillingController;
use App\Identity\Contracts\Policy\PlatformTenantDirectoryInterface;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

use const JSON_THROW_ON_ERROR;

final class PlatformAiBillingControllerTest extends TestCase
{
    #[Test]
    public function operatorConfiguresAndReportsCentralAccounting(): void
    {
        $tenant = new Tenant('billing-test', 'Billing test');
        $directory = $this->createStub(PlatformTenantDirectoryInterface::class);
        $directory->method('operatorId')->willReturn(Uuid::v7());
        $directory->method('findTenant')->willReturnMap([['billing-test', $tenant]]);
        $directory->method('listTenants')->willReturn([$tenant]);
        $dsn = $_SERVER['METRICS_REDIS_DSN'] ?? $_ENV['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);
        $global = new CloudGlobalBudget($dsn, 'test:platform-controller:'.Uuid::v7()->toRfc4122().':');
        $reporter = new PlatformAiReportService($global, $directory);
        $controller = new PlatformAiBillingController($global, $reporter, $directory);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $month = $now->format('Y-m');
        self::assertSame(200, $controller->configure(self::body(['monthly_tokens' => 100000, 'enabled' => true]))->getStatusCode());
        self::assertSame(200, $controller->allocation(self::body(['tenant' => 'billing-test', 'enabled' => true, 'monthly_tokens' => 10000, 'daily_tokens' => 1000, 'weekly_tokens' => 3000, 'reason' => 'Test allocation']))->getStatusCode());
        self::assertSame(200, $controller->tariff(self::body(['model' => 'test-model', 'version' => 'v1', 'tier' => 'default', 'input' => '2', 'output' => '10', 'cache_read' => '0.1', 'cache_creation' => '2.5']))->getStatusCode());
        self::assertSame(200, $controller->revenue(self::body(['tenant' => 'billing-test', 'month' => $month, 'revenue_usd' => '30.25', 'reason' => 'Subscription']))->getStatusCode());
        $id = Uuid::v7();
        $global->reserve($tenant->getCode(), $id, 1000000000);
        $global->settle($tenant->getCode(), $id, 45000000, $now);
        $global->publishUsage('receipt', $month, ['tenant' => $tenant->getCode(), 'plan' => 'starter', 'funding' => 'cloud', 'model' => 'test-model'], ['calls' => 1, 'billing_microtokens' => 45000000, 'cost_pico_usd' => 90000000]);
        $body = self::report($controller->report(Request::create('/?month='.$month)));
        self::assertSame(45, $body['budget']['consumed_tokens']);
        self::assertSame(99955, $body['budget']['remaining_tokens']);
        self::assertSame('30.250000', $body['tenants'][0]['revenue_usd']);
        self::assertSame('30.249910', $body['tenants'][0]['profit_usd']);
        self::assertSame('0.000090', $body['rows'][0]['provider_cost_usd']);
        self::assertSame('v1', $body['tariffs']['test-model|default']['version']);
        self::assertNotEmpty($body['audit']);
        self::assertSame($tenant->getId()->toRfc4122(), $global->allocation('billing-test')['registry_id'] ?? null);
        // Turning funding off preserves current accounting.
        $controller->configure(self::body(['monthly_tokens' => 100000, 'enabled' => false]));
        self::assertFalse($global->snapshot()['enabled']);
        self::assertSame(45000000, $global->snapshot()['consumed_microtokens']);
    }

    #[Test]
    public function malformedOperatorInputsAreRejectedBeforeMutation(): void
    {
        $directory = $this->createStub(PlatformTenantDirectoryInterface::class);
        $directory->method('findTenant')->willReturn(new Tenant('billing-test', 'Test'));
        $global = new CloudGlobalBudget('');
        $controller = new PlatformAiBillingController($global, new PlatformAiReportService($global, $directory), $directory);
        $invalid = [
            static fn () => $controller->configure(self::body(['enabled' => 'true', 'monthly_tokens' => 100])),
            static fn () => $controller->configure(self::body(['enabled' => true, 'monthly_tokens' => -1])),
            static fn () => $controller->allocation(self::body(['tenant' => 'billing-test', 'enabled' => true, 'reason' => '', 'monthly_tokens' => 100])),
            static fn () => $controller->allocation(self::body(['tenant' => 'billing-test', 'enabled' => true, 'reason' => 'Invalid', 'monthly_tokens' => 100, 'daily_tokens' => 120, 'weekly_tokens' => 100])),
            static fn () => $controller->tariff(self::body(['model' => 'bad model', 'version' => 'v1'])),
            static fn () => $controller->tariff(self::body(['model' => 'valid-model', 'version' => 'v1', 'input' => '0', 'output' => '2', 'cache_read' => '0', 'cache_creation' => '0'])),
            static fn () => $controller->revenue(self::body(['tenant' => 'billing-test', 'month' => '2026-99', 'reason' => 'Invalid', 'revenue_usd' => '30'])),
            static fn () => $controller->revenue(self::body(['tenant' => 'billing-test', 'month' => '2026-12', 'reason' => 'Invalid', 'revenue_usd' => '-1'])),
        ];
        foreach ($invalid as $call) {
            try {
                $call();
                self::fail('Invalid operator request was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertSame(400, $exception->getStatusCode());
            }
        }
        self::assertFalse(self::report($controller->report(Request::create('/')))['configured']);
        $this->expectException(NotFoundHttpException::class);
        $controller->allocation(self::body(['tenant' => null, 'enabled' => true, 'reason' => 'Invalid']));
    }

    /** @param array<string, mixed> $data */
    private static function body(array $data): Request
    {
        return Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return array{configured: bool, budget: array<string, mixed>, tenants: list<array<string,mixed>>, rows: list<array<string,mixed>>, tariffs: array<string, array<string,mixed>>, audit: array<string,mixed>} */
    private static function report(JsonResponse $response): array
    {
        $content = $response->getContent();
        self::assertIsString($content);
        /** @var array{configured: bool, budget: array<string, mixed>, tenants: list<array<string,mixed>>, rows: list<array<string,mixed>>, tariffs: array<string, array<string,mixed>>, audit: array<string,mixed>} $report */
        $report = json_decode($content, true, flags: JSON_THROW_ON_ERROR);

        return $report;
    }
}
