<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use App\Agent\Application\Cost\CloudAiFunding;
use App\Agent\Application\Cost\PlatformAiReportService;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Agent\Presentation\Controller\AgentPackageController;
use App\Agent\Presentation\Controller\PlatformAiBillingController;
use App\Identity\Contracts\Policy\PlatformTenantDirectoryInterface;
use App\Shared\Application\TenantContext;
use App\Shared\Application\UserIdentityAware;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Uid\Uuid;

use const JSON_THROW_ON_ERROR;

final class AiTokenPackageControllerTest extends TestCase
{
    #[Test]
    public function customerRequestsAndOperatorConfirmsOnlyVerifiedPayment(): void
    {
        $tenant = new Tenant('package-controller', 'Package controller');
        $registry = $this->registry();
        $registry->configure(10000000, true);
        $registry->setAllocation($tenant->getCode(), 'starter', true, true, new AiTokenLimits(1000000, 100000, 250000), 'operator', 'Test', $tenant->getId()->toRfc4122());
        $context = new TenantContext();
        $context->set($tenant);
        $security = $this->createStub(Security::class);
        $principal = $this->createStub(UserIdentityAware::class);
        $principal->method('getId')->willReturn(Uuid::v7());
        $security->method('getUser')->willReturn($principal);
        $quota = new AiTokenQuotaService($this->createStub(Connection::class), $registry);
        $cloud = new CloudAiFunding($quota, $tenant->getCode(), true, 'sk-ant-fake', $registry);
        $customer = new AgentPackageController($context, $security, $cloud, $registry);
        $requestId = Uuid::v7()->toRfc4122();
        $request = self::body(['id' => $requestId, 'tokens' => 1000000]);
        self::assertSame(200, $customer->request($request)->getStatusCode());
        self::assertSame(200, $customer->request($request)->getStatusCode());
        self::assertSame([], $registry->packageGrants($tenant->getCode()));
        $directory = $this->createStub(PlatformTenantDirectoryInterface::class);
        $directory->method('operatorId')->willReturn(Uuid::v7());
        $directory->method('findTenant')->willReturn($tenant);
        $operator = new PlatformAiBillingController($registry, new PlatformAiReportService($registry, $directory), $directory);
        $grant = ['tenant' => $tenant->getCode(), 'source' => 'paid', 'request_id' => $requestId, 'reference' => 'payment-ref', 'reason' => 'Payment verified', 'expires_at' => new DateTimeImmutable('+30 days')->format('Y-m-d'), 'tokens' => 1000000];
        try {
            $operator->grantPackage(self::body($grant));
            self::fail('Unverified payment was accepted.');
        } catch (BadRequestHttpException $exception) {
            self::assertSame(400, $exception->getStatusCode());
        }
        $grant['payment_verified'] = true;
        self::assertSame(200, $operator->grantPackage(self::body($grant))->getStatusCode());
        self::assertSame(200, $operator->grantPackage(self::body($grant))->getStatusCode());
        self::assertCount(1, $registry->packageGrants($tenant->getCode()));
        $cancelled = Uuid::v7()->toRfc4122();
        $customer->request(self::body(['id' => $cancelled, 'tokens' => 5000000]));
        self::assertSame(200, $customer->cancel($cancelled)->getStatusCode());
        self::assertSame('cancelled', $registry->packageRequests($tenant->getCode())[$cancelled]['status']);
        $context->set(new Tenant('other', 'Other'));
        $this->expectException(AccessDeniedHttpException::class);
        $customer->cancel($requestId);
    }

    #[Test]
    public function invalidRequestsAndCancelledPurchasesCannotCreateTokens(): void
    {
        $tenant = new Tenant('package-invalid', 'Invalid package');
        $registry = $this->registry();
        $registry->configure(1000000, true);
        $registry->setAllocation($tenant->getCode(), 'starter', true, true, new AiTokenLimits(1000000, 100000, 250000), 'operator', 'Test', $tenant->getId()->toRfc4122());
        $context = new TenantContext();
        $context->set($tenant);
        $security = $this->createStub(Security::class);
        $principal = $this->createStub(UserIdentityAware::class);
        $principal->method('getId')->willReturn(Uuid::v7());
        $security->method('getUser')->willReturn($principal);
        $cloud = new CloudAiFunding(new AiTokenQuotaService($this->createStub(Connection::class), $registry), $tenant->getCode(), true, 'sk-ant-fake', $registry);
        $customer = new AgentPackageController($context, $security, $cloud, $registry);
        foreach ([static fn () => $customer->request(self::body(['id' => 'bad', 'tokens' => 1000000])), static fn () => $customer->request(self::body(['id' => Uuid::v7()->toRfc4122(), 'tokens' => 1])), static fn () => $customer->cancel('bad'), static fn () => $customer->cancel(Uuid::v7()->toRfc4122())] as $invalid) {
            try {
                $invalid();
                self::fail('Invalid package operation was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertSame(400, $exception->getStatusCode());
            }
        }
        self::assertSame([], $registry->packageGrants($tenant->getCode()));
        $registry->configure(1000000, false);
        $this->expectException(AccessDeniedHttpException::class);
        $customer->request(self::body(['id' => Uuid::v7()->toRfc4122(), 'tokens' => 1000000]));
    }

    /** @param array<string, mixed> $data */
    private static function body(array $data): Request
    {
        return Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function registry(): CloudGlobalBudget
    {
        $dsn = $_SERVER['METRICS_REDIS_DSN'] ?? $_ENV['METRICS_REDIS_DSN'] ?? 'redis://redis:6379/0';
        self::assertIsString($dsn);

        return new CloudGlobalBudget($dsn, 'test:package-controller:'.Uuid::v7()->toRfc4122().':');
    }
}
