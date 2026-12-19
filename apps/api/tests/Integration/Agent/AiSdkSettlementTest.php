<?php

declare(strict_types=1);

namespace App\Tests\Integration\Agent;

use Anthropic\Client;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Core\Implementation\DiscoveredHttpClient;
use App\Agent\Application\Cost\CloudAiFunding;
use App\Agent\Application\Cost\UsageTariff;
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
use Throwable;
use Zenstruck\Foundry\Test\ResetDatabase;

final class AiSdkSettlementTest extends KernelTestCase
{
    use ResetDatabase;

    #[Test]
    public function streamingReceiptsSettleAndConfirmedErrorsReleaseWhileAmbiguousErrorsRetainHolds(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant('sdk-settlement', 'SDK settlement');
        $em->persist($tenant);
        $em->flush();
        $binder = self::getContainer()->get(TenantScopeBinder::class);
        $binder->bind($tenant);
        $quota = self::getContainer()->get(AiTokenQuotaService::class);
        $cloud = new CloudAiFunding($quota, $tenant->getCode(), true, 'sk-ant-fake');
        $stream = <<<'SSE'
            event: message_start
            data: {"type":"message_start","message":{"id":"stream-response","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":[],"stop_reason":null,"stop_sequence":null,"usage":{"input_tokens":20,"output_tokens":0}}}

            event: content_block_start
            data: {"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}

            event: content_block_delta
            data: {"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"OK"}}

            event: content_block_stop
            data: {"type":"content_block_stop","index":0}

            event: message_delta
            data: {"type":"message_delta","delta":{"stop_reason":"end_turn","stop_sequence":null},"usage":{"output_tokens":5}}

            event: message_stop
            data: {"type":"message_stop"}

            SSE;
        $transport = new MockHandler([
            new Response(200, ['Content-Type' => 'text/event-stream'], $stream."\n"),
            new Response(401, ['Content-Type' => 'application/json'], '{"error":{"type":"authentication_error","message":"Rejected"}}'),
            new Response(400, ['Content-Type' => 'application/json'], '{"error":{"type":"invalid_request_error","message":"Rejected"}}'),
            new Response(429, ['Content-Type' => 'application/json'], '{"error":{"type":"rate_limit_error","message":"Rejected"}}'),
            new Response(500, ['Content-Type' => 'application/json'], '{"error":{"type":"api_error","message":"Uncertain"}}'),
        ]);
        $sdk = new Client(apiKey: 'sk-ant-fake', requestOptions: ['transporter' => DiscoveredHttpClient::wrap(new HttpClient(['handler' => HandlerStack::create($transport)]))]);
        $keys = $this->createStub(ByokKeyResolverInterface::class);
        $builder = $this->createStub(AnthropicClientBuilderInterface::class);
        $builder->method('build')->willReturn($sdk);
        $llm = new SdkAgentLlmClient(new AnthropicClientFactory($keys, $builder, 0, 1.0, $cloud), 1024, 0, 1.0, self::getContainer()->get(UsageLedger::class), self::getContainer()->get(AiTokenReservationService::class));
        $text = '';
        $messages = [['role' => 'user', 'content' => 'Test']];
        $response = $llm->createStreaming($tenant, AgentModel::SONNET, 'Test', $messages, [], false, static function (string $delta) use (&$text): void { $text .= $delta; });
        self::assertSame('OK', $text);
        self::assertSame('stream-response', $response->providerMessageId);
        self::assertSame(45 * UsageTariff::TOKEN_SCALE, $quota->snapshot($tenant)->day->consumedMicrotokens);
        self::assertSame(0, $quota->snapshot($tenant)->day->reservedMicrotokens);
        $ignore = static function (string $delta): void {};
        foreach ([AgentUnavailableException::class, BadRequestException::class, RateLimitException::class] as $expected) {
            try {
                $llm->createStreaming($tenant, AgentModel::SONNET, 'Test', $messages, [], false, $ignore);
                self::fail('Confirmed provider rejection was accepted.');
            } catch (Throwable $exception) {
                self::assertInstanceOf($expected, $exception);
            }
            self::assertSame(0, $quota->snapshot($tenant)->day->reservedMicrotokens);
        }
        try {
            $llm->create($tenant, AgentModel::SONNET, 'Test', $messages, []);
            self::fail('Ambiguous provider failure must be propagated.');
        } catch (Throwable $exception) {
            self::assertNotInstanceOf(AgentUnavailableException::class, $exception);
            self::assertGreaterThan(0, $quota->snapshot($tenant)->day->reservedMicrotokens);
        }
        self::assertSame(0, $transport->count());
        $binder->release();
    }
}
