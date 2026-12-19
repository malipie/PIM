<?php

declare(strict_types=1);

namespace App\Tests\Unit\ApiConfigurator;

use App\ApiConfigurator\Application\ApiProfileLimitProvider;
use App\ApiConfigurator\Application\ApiProfileResolver;
use App\ApiConfigurator\Domain\Entity\ApiProfile;
use App\ApiConfigurator\Domain\Enum\OutputFormat;
use App\ApiConfigurator\Domain\Repository\ApiProfileRepositoryInterface;
use App\Shared\Application\Auth\ApiKeyPrincipal;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

final class ApiProfileLimitProviderTest extends TestCase
{
    public function testProfileChoiceAndUnqualifiedMultiProfileRequests(): void
    {
        $first = new ApiProfile('first', 'First', OutputFormat::JSON_LD);
        $second = new ApiProfile('second', 'Second', OutputFormat::JSON_LD);
        $first->setRateLimitPerHour(12);
        $second->setRateLimitPerHour(23);
        $key = $this->createStub(ApiKeyPrincipal::class);
        $key->method('scopes')->willReturn(['first', 'second', 'deleted']);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($key);
        $repository = $this->createStub(ApiProfileRepositoryInterface::class);
        $repository->method('findByCode')->willReturnMap([['first', $first], ['second', $second], ['deleted', null]]);
        $provider = new ApiProfileLimitProvider(new ApiProfileResolver($security, $repository), $repository);
        $request = Request::create('/api/products');
        self::assertSame([$first->getId()->toRfc4122() => 12, $second->getId()->toRfc4122() => 23], $provider->limits($key, $request));
        $request->headers->set('X-PIM-Profile', 'second');
        self::assertSame([$second->getId()->toRfc4122() => 23], $provider->limits($key, $request));
    }
}
