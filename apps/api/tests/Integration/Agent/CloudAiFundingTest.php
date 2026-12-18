<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use Anthropic\Client;
use App\Agent\Application\AgentFeatureGuard;
use App\Agent\Application\Cost\CloudAiFunding;
use App\Agent\Application\Limits\AiTokenLimits;
use App\Agent\Domain\Entity\AgentUsageEntry;
use App\Agent\Domain\Exception\AgentUnavailableException;
use App\Agent\Infrastructure\Anthropic\AnthropicClientBuilderInterface;
use App\Agent\Infrastructure\Anthropic\AnthropicClientFactory;
use App\Agent\Infrastructure\Anthropic\SdkAgentLlmClient;
use App\Agent\Infrastructure\Billing\AiTokenQuotaService;
use App\Agent\Infrastructure\Billing\AiTokenReservationService;
use App\Agent\Infrastructure\Billing\UsageLedger;
use App\Identity\Contracts\Byok\AgentModel;
use App\Identity\Contracts\Byok\ByokKeyResolverInterface;
use App\Shared\Domain\Tenant;
use App\Shared\Infrastructure\Tenant\TenantScopeBinder;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\ResetDatabase;

final class CloudAiFundingTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function cloudUsesItsOwnKeyAndLedgerWithoutByokAndNeverFallsBack(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('cloud', 'Cloud');
        $em->persist($tenant);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $quota = self::getContainer()->get(AiTokenQuotaService::class);
        $cloud = new CloudAiFunding($quota, 'cloud', true, 'sk-ant-cloud-test');
        $byok = $this->createMock(ByokKeyResolverInterface::class);
        $byok->expects(self::never())->method('hasActiveKey');
        $byok->expects(self::never())->method('resolveKey');
        $guard = new AgentFeatureGuard($byok, true, $cloud);
        self::assertTrue($guard->isEnabled($tenant));
        $transport = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], <<<'JSON'
            {"id":"cloud-msg","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":[{"type":"text","text":"OK"}],"stop_reason":"end_turn","usage":{"input_tokens":20,"output_tokens":5}}
            JSON), new Response(401, ['Content-Type' => 'application/json'], '{"error":{"type":"authentication_error","message":"Rejected"}}')]);
        $sdk = new Client(apiKey: 'sk-ant-cloud-test', requestOptions: ['transporter' => new HttpClient(['handler' => HandlerStack::create($transport)])]);
        $builder = $this->createMock(AnthropicClientBuilderInterface::class);
        $builder->expects(self::exactly(2))->method('build')->with('sk-ant-cloud-test', self::anything())->willReturn($sdk);
        $factory = new AnthropicClientFactory($byok, $builder, 0, 1.0, $cloud);
        $llm = new SdkAgentLlmClient($factory, 1024, 0, 1.0, self::getContainer()->get(UsageLedger::class), self::getContainer()->get(AiTokenReservationService::class));
        $llm->create($tenant, AgentModel::SONNET, 'Test', [['role' => 'user', 'content' => 'Test']], []);
        $entry = $em->getRepository(AgentUsageEntry::class)->findOneBy(['providerMessageId' => 'cloud-msg']);
        self::assertInstanceOf(AgentUsageEntry::class, $entry);
        self::assertSame('cloud', $entry->funding);
        self::assertSame(45_000_000, $entry->billingMicrotokens);
        self::assertSame('byok', $factory->funding(new Tenant('other', 'Other')));
        try {
            $llm->create($tenant, AgentModel::SONNET, 'Test', [['role' => 'user', 'content' => 'Test']], []);
            self::fail('An invalid managed credential must fail without falling back.');
        } catch (AgentUnavailableException $exception) {
            self::assertSame(403, $exception->getStatusCode());
            self::assertStringContainsString('credential', $exception->getMessage());
        }
        $quota->changeLimits($tenant, new AiTokenLimits(0, 0, 0), 'Entitlement revoked');
        self::assertSame('cloud_unavailable', $guard->unavailabilityReason($tenant));
        $this->expectException(AgentUnavailableException::class);
        $factory->forTenant($tenant);
    }

    #[Test]
    public function missingManagedSecretAndExplicitOffDoNotSelectByok(): void
    {
        self::bootKernel();
        $quota = self::getContainer()->get(AiTokenQuotaService::class);
        $tenant = new Tenant('cloud', 'Cloud');
        $byok = $this->createMock(ByokKeyResolverInterface::class);
        $byok->expects(self::never())->method('hasActiveKey');
        foreach ([new CloudAiFunding($quota, 'cloud', true, ''), new CloudAiFunding($quota, 'cloud', false, 'sk-ant-cloud-test')] as $cloud) {
            self::assertTrue($cloud->selected($tenant));
            self::assertSame('cloud_unavailable', new AgentFeatureGuard($byok, true, $cloud)->unavailabilityReason($tenant));
        }
    }
}
