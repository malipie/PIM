<?php

declare(strict_types=1);

namespace App\Agent\Presentation\Controller;

use App\Agent\Application\Cost\PlatformAiReportService;
use App\Agent\Application\Cost\UsageTariff;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Infrastructure\Billing\CloudGlobalBudget;
use App\Identity\Contracts\Attribute\RequiresPermission;
use App\Identity\Contracts\Policy\PlatformTenantDirectoryInterface;
use App\Shared\Domain\Tenant;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Lives under the existing platform-only tenant route prefix. */
#[Route('/api/admin/tenants/ai-billing')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final readonly class PlatformAiBillingController
{
    public function __construct(
        private CloudGlobalBudget $global,
        private PlatformAiReportService $reporter,
        private PlatformTenantDirectoryInterface $directory,
    ) {
    }

    #[Route('', name: 'pim_platform_ai_billing_report', methods: ['GET'])]
    #[RequiresPermission(module: 'platform.tenants', action: 'manage')]
    public function report(Request $request): JsonResponse
    {
        $month = $request->query->getString('month', new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m'));
        $this->assertMonth($month);

        return new JsonResponse($this->reporter->report($month));
    }

    #[Route('/config', name: 'pim_platform_ai_billing_config', methods: ['POST'])]
    #[RequiresPermission(module: 'platform.tenants', action: 'manage')]
    public function configure(Request $request): JsonResponse
    {
        $body = $request->toArray();
        $enabled = $body['enabled'] ?? null;
        if (!\is_bool($enabled)) {
            throw new BadRequestHttpException('enabled must be a boolean.');
        }
        $this->global->configure(self::tokens($body['monthly_tokens'] ?? null), $enabled, $this->actor());

        return new JsonResponse(['updated' => true]);
    }

    #[Route('/allocation', name: 'pim_platform_ai_billing_allocation', methods: ['POST'])]
    #[RequiresPermission(module: 'platform.tenants', action: 'manage')]
    public function allocation(Request $request): JsonResponse
    {
        $body = $request->toArray();
        $tenant = $this->tenant($body['tenant'] ?? null);
        $enabled = $body['enabled'] ?? null;
        $reason = $body['reason'] ?? null;
        if (!\is_bool($enabled) || !\is_string($reason) || '' === trim($reason)) {
            throw new BadRequestHttpException('enabled and a reason are required.');
        }
        $limits = null;
        if (isset($body['monthly_tokens']) || isset($body['daily_tokens']) || isset($body['weekly_tokens'])) {
            try {
                $limits = new AiTokenLimits(self::tokens($body['monthly_tokens'] ?? null), self::tokens($body['daily_tokens'] ?? null), self::tokens($body['weekly_tokens'] ?? null));
            } catch (InvalidArgumentException $exception) {
                throw new BadRequestHttpException($exception->getMessage());
            }
        }
        $this->global->setAllocation($tenant->getCode(), $tenant->getPlan(), $tenant->isActive(), $enabled, $limits, $this->actor(), $reason, $tenant->getId()->toRfc4122());

        return new JsonResponse(['updated' => true]);
    }

    #[Route('/tariff', name: 'pim_platform_ai_billing_tariff', methods: ['POST'])]
    #[RequiresPermission(module: 'platform.tenants', action: 'manage')]
    public function tariff(Request $request): JsonResponse
    {
        $body = $request->toArray();
        $model = $body['model'] ?? null;
        $tier = $body['tier'] ?? 'default';
        $version = $body['version'] ?? null;
        if (!\is_string($model) || 1 !== preg_match('/^[a-zA-Z0-9._-]{1,128}$/D', $model) || !\in_array($tier, ['default', 'long'], true) || !\is_string($version) || 1 !== preg_match('/^[a-zA-Z0-9._-]{1,32}$/D', $version)) {
            throw new BadRequestHttpException('Provide a model, default/long tier and unique tariff version.');
        }
        try {
            $tariff = UsageTariff::fromSnapshot(['version' => $version, 'input' => self::rate($body['input'] ?? null), 'output' => self::rate($body['output'] ?? null), 'cache_read' => self::rate($body['cache_read'] ?? null), 'cache_creation' => self::rate($body['cache_creation'] ?? null)]);
            if ($tariff->input <= 0 || $tariff->output <= 0) {
                throw new InvalidArgumentException('Input and output rates must be positive.');
            }
        } catch (InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        }
        $this->global->setTariff($model, $tier, $tariff, $this->actor());

        return new JsonResponse(['updated' => true]);
    }

    #[Route('/revenue', name: 'pim_platform_ai_billing_revenue', methods: ['POST'])]
    #[RequiresPermission(module: 'platform.tenants', action: 'manage')]
    public function revenue(Request $request): JsonResponse
    {
        $body = $request->toArray();
        $tenant = $this->tenant($body['tenant'] ?? null);
        $month = $body['month'] ?? null;
        $reason = $body['reason'] ?? null;
        if (!\is_string($month) || !\is_string($reason) || '' === trim($reason)) {
            throw new BadRequestHttpException('Month and revenue adjustment reason are required.');
        }
        $this->assertMonth($month);
        $amount = $body['revenue_usd'] ?? null;
        if (!\is_string($amount) || 1 !== preg_match('/^\d{1,6}(?:\.\d{1,6})?$/D', $amount)) {
            throw new BadRequestHttpException('Revenue must be a nonnegative decimal USD amount.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $picoUsd = (int) $whole * 1_000_000_000_000 + (int) str_pad($fraction, 12, '0');
        $this->global->setRevenue($tenant->getCode(), $month, $picoUsd, $this->actor(), $reason);

        return new JsonResponse(['updated' => true]);
    }

    #[Route('/package-grant', name: 'pim_platform_ai_package_grant', methods: ['POST'])]
    #[RequiresPermission(module: 'platform.tenants', action: 'manage')]
    public function grantPackage(Request $request): JsonResponse
    {
        $body = $request->toArray();
        $tenant = $this->tenant($body['tenant'] ?? null);
        $source = $body['source'] ?? null;
        $reference = $body['reference'] ?? null;
        $reason = $body['reason'] ?? null;
        $expires = $body['expires_at'] ?? null;
        $requestId = $body['request_id'] ?? null;
        if ('paid' === $source && true !== ($body['payment_verified'] ?? false)) {
            throw new BadRequestHttpException('Confirm that the payment was verified.');
        }
        if (!\is_string($source) || !\is_string($reference) || strlen($reference) > 160 || !\is_string($reason) || strlen($reason) > 500 || !\is_string($expires) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/D', $expires) || (null !== $requestId && !\is_string($requestId))) {
            throw new BadRequestHttpException('Source, reference, reason and expiration date (YYYY-MM-DD) are required.');
        }
        $expiration = DateTimeImmutable::createFromFormat('!Y-m-d', $expires, new DateTimeZone('UTC'));
        if (false === $expiration || $expires !== $expiration->format('Y-m-d')) {
            throw new BadRequestHttpException('Invalid expiration date.');
        }
        try {
            $this->global->syncTenantPlan($tenant->getCode(), $tenant->getPlan(), $tenant->isActive(), $this->actor(), $tenant->getId()->toRfc4122());
            $this->global->grantPackage($tenant->getCode(), $source, trim($reference), self::tokens($body['tokens'] ?? null), $expiration, $this->actor(), trim($reason), $requestId);
        } catch (InvalidArgumentException $exception) {
            throw new BadRequestHttpException($exception->getMessage());
        }

        return new JsonResponse(['updated' => true]);
    }

    private function actor(): string
    {
        return $this->directory->operatorId()->toRfc4122();
    }

    private function tenant(mixed $code): Tenant
    {
        $tenant = \is_string($code) ? $this->directory->findTenant($code) : null;
        if (!$tenant instanceof Tenant) {
            throw new NotFoundHttpException('Tenant not found in the platform registry.');
        }

        return $tenant;
    }

    private function assertMonth(string $month): void
    {
        if (1 !== preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) {
            throw new BadRequestHttpException('Month must use YYYY-MM.');
        }
    }

    private static function tokens(mixed $value): int
    {
        if (!\is_int($value) || $value < 0 || $value > 1_000_000_000) {
            throw new BadRequestHttpException('Token limits must be whole nonnegative numbers up to one billion.');
        }

        return $value;
    }

    private static function rate(mixed $value): int
    {
        if (!\is_string($value) || 1 !== preg_match('/^\d{1,3}(?:\.\d{1,6})?$/D', $value)) {
            throw new InvalidArgumentException('Rates must be decimal USD per million provider tokens.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return (int) $whole * 1_000_000 + (int) str_pad($fraction, 6, '0');
    }
}
