<?php

declare(strict_types=1);

namespace App\Tests\Unit\Agent;

use Anthropic\Client;
use Anthropic\Messages\Message;
use Anthropic\Messages\RedactedThinkingBlock;
use Anthropic\Messages\ThinkingBlock;
use Anthropic\Messages\ToolUseBlock;
use Anthropic\Messages\Usage;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Infrastructure\Anthropic\AnthropicClientBuilderInterface;
use App\Agent\Infrastructure\Anthropic\AnthropicClientFactory;
use App\Agent\Infrastructure\Anthropic\SdkAgentLlmClient;
use App\Identity\Contracts\Byok\ByokKeyResolverInterface;
use App\Shared\Domain\Tenant;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

use const JSON_THROW_ON_ERROR;

final class SdkAgentLlmClientTest extends TestCase
{
    #[Test]
    public function normalizesRawToolInputAndKeepsSignedBlocksForAnthropic(): void
    {
        $toolUse = ToolUseBlock::with('tool-1', [], 'search_catalog');
        $toolUse['input'] = (object) [
            'query' => 'buty',
            'filter_dsl' => (object) ['operator' => 'AND', 'conditions' => []],
        ];
        $message = Message::with(
            id: 'message-1',
            container: null,
            content: [ThinkingBlock::with('signed', ''), RedactedThinkingBlock::with('opaque'), $toolUse],
            diagnostics: null,
            model: 'claude-test',
            stopDetails: null,
            stopReason: AgentLlmResponse::STOP_TOOL_USE,
            stopSequence: null,
            usage: new Usage()->withInputTokens(10)->withOutputTokens(5),
        );

        $client = new ReflectionClass(SdkAgentLlmClient::class)->newInstanceWithoutConstructor();
        $normalize = new ReflectionMethod(SdkAgentLlmClient::class, 'normalize');
        $response = $normalize->invoke($client, $message, 12, 4);

        self::assertInstanceOf(AgentLlmResponse::class, $response);
        self::assertSame([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'signed'],
            ['type' => 'redacted_thinking', 'data' => 'opaque'],
        ], \array_slice($response->contentBlocks, 0, 2));
        self::assertSame([[
            'type' => 'tool_use',
            'id' => 'tool-1',
            'name' => 'search_catalog',
            'input' => [
                'query' => 'buty',
                'filter_dsl' => ['operator' => 'AND', 'conditions' => []],
            ],
        ]], $response->visibleBlocks());
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function thinkingModes(): iterable
    {
        yield 'Haiku' => ['claude-haiku-5-5', 'disabled'];
        yield 'Sonnet' => ['claude-sonnet-5-5', 'between_tools'];
        yield 'Opus' => ['claude-opus-5-5', null];
    }

    #[Test]
    #[DataProvider('thinkingModes')]
    public function sendsLowEffortAndReplaysSignedThinkingWithToolResults(string $model, ?string $thinkingMode): void
    {
        $transport = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], <<<'JSON'
            {"id":"msg_1","type":"message","role":"assistant","model":"claude-opus-5-5","content":[{"type":"text","text":"Gotowe"}],"stop_reason":"end_turn","usage":{"input_tokens":20,"output_tokens":5}}
            JSON)]);
        $sdk = new Client(apiKey: 'sk-ant-test', requestOptions: [
            'transporter' => new HttpClient(['handler' => HandlerStack::create($transport)]),
        ]);
        $keys = $this->createStub(ByokKeyResolverInterface::class);
        $keys->method('resolveKey')->willReturn('sk-ant-test');
        $builder = $this->createStub(AnthropicClientBuilderInterface::class);
        $builder->method('build')->willReturn($sdk);
        $client = new SdkAgentLlmClient(new AnthropicClientFactory($keys, $builder, 0, 1.0), 1024, 0, 1.0);

        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'signed'];
        $response = $client->create(new Tenant('demo', 'Demo'), $model, 'Use the tool.', [
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Pokaż dane produktu']]],
            ['role' => 'assistant', 'content' => [$thinking, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'read', 'input' => ['sku' => 'A1']]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'toolUseID' => 'toolu_1', 'content' => 'Found']]],
        ], [['name' => 'read', 'inputSchema' => ['type' => 'object']]]);

        self::assertSame([['type' => 'text', 'text' => 'Gotowe']], $response->visibleBlocks());
        $request = $transport->getLastRequest();
        self::assertNotNull($request);
        /** @var array{model: string, output_config: array{effort: string}, thinking?: array{type: string}, messages: list<array{content: list<array<string, mixed>>}>} $body */
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($model, $body['model']);
        self::assertSame(['effort' => 'low'], $body['output_config']);
        self::assertSame($thinkingMode, $body['thinking']['type'] ?? null);
        self::assertEquals($thinking, $body['messages'][1]['content'][0]);
        self::assertSame('toolu_1', $body['messages'][2]['content'][0]['tool_use_id'] ?? null);
    }
}
