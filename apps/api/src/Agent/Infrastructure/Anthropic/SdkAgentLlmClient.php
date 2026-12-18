<?php

declare(strict_types=1);

namespace App\Agent\Infrastructure\Anthropic;

use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use Anthropic\Messages\Message;
use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\RedactedThinkingBlock;
use Anthropic\Messages\TextBlock;
use Anthropic\Messages\TextDelta;
use Anthropic\Messages\ThinkingBlock;
use Anthropic\Messages\ThinkingConfigBetweenTools;
use Anthropic\Messages\ThinkingConfigDisabled;
use Anthropic\Messages\ToolUseBlock;
use App\Agent\Application\Cost\UsageAttribution;
use App\Agent\Application\Limits\AiRequestBudgetEstimator;
use App\Agent\Application\Llm\AgentLlmClientInterface;
use App\Agent\Application\Llm\AgentLlmResponse;
use App\Agent\Application\Llm\StreamingAgentLlmClientInterface;
use App\Agent\Domain\Exception\AgentUnavailableException;
use App\Agent\Infrastructure\Billing\AiTokenReservationService;
use App\Agent\Infrastructure\Billing\UsageLedger;
use App\Identity\Contracts\Byok\AgentModel;
use App\Shared\Domain\Tenant;
use LogicException;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * AGENT-P1-03 (#1955) — the only network-facing piece of the loop:
 * builds the per-tenant SDK client (BYOK, P0-06; retry/backoff lives
 * in the SDK transport) and normalizes the response into the
 * provider-agnostic {@see AgentLlmResponse}.
 */
final readonly class SdkAgentLlmClient implements AgentLlmClientInterface, StreamingAgentLlmClientInterface
{
    private const int BACKGROUND_MAX_TOKENS = 4096;
    private const int OPUS_INTERACTIVE_MAX_TOKENS = 2048;

    public function __construct(
        private AnthropicClientFactory $clientFactory,
        private int $interactiveMaxTokens,
        private int $interactiveMaxRetries,
        private float $interactiveTimeoutSeconds,
        private ?UsageLedger $ledger = null,
        private ?AiTokenReservationService $reservations = null,
    ) {
    }

    public function create(Tenant $tenant, string $model, string $system, array $messages, array $tools, bool $promptCaching = true, ?UsageAttribution $attribution = null): AgentLlmResponse
    {
        $funding = $this->clientFactory->funding($tenant);
        $client = $this->clientFactory->forTenant($tenant);
        $startedAt = microtime(true);
        [$systemArg, $messageArgs] = $this->cacheArguments($system, $messages, $promptCaching);

        $reservation = $this->reserve($tenant, $model, $systemArg, $messageArgs, $tools, self::BACKGROUND_MAX_TOKENS, $funding, $attribution);
        try {
            $message = $client->messages->create(
                model: $model,
                maxTokens: self::BACKGROUND_MAX_TOKENS,
                // @phpstan-ignore argument.type
                system: $systemArg,
                // Wire-shape arrays; the SDK normalizes them (camelCase keys).
                // @phpstan-ignore argument.type
                messages: $messageArgs,
                // @phpstan-ignore argument.type
                tools: $tools,
                outputConfig: \in_array($model, AgentModel::SELECTABLE, true) ? ['effort' => 'low'] : null,
                thinking: $this->thinking($model),
                requestOptions: null !== $this->reservations ? ['maxRetries' => 0] : null,
            );
        } catch (AuthenticationException|PermissionDeniedException) {
            $this->failReservation($tenant, $reservation, true);
            throw AgentUnavailableException::invalidProviderCredential();
        } catch (BadRequestException|RateLimitException $failure) {
            $this->failReservation($tenant, $reservation, true);
            throw $failure;
        } catch (Throwable $failure) {
            $this->failReservation($tenant, $reservation, false);
            throw $failure;
        }

        $durationMs = $this->elapsedMs($startedAt);

        $response = $this->normalize($message, $durationMs, $durationMs);
        $this->settle($tenant, $reservation, $model, $response, $attribution, $funding);

        return $response;
    }

    public function createStreaming(
        Tenant $tenant,
        string $model,
        string $system,
        array $messages,
        array $tools,
        bool $promptCaching,
        callable $onTextDelta,
        ?UsageAttribution $attribution = null,
    ): AgentLlmResponse {
        $funding = $this->clientFactory->funding($tenant);
        $client = $this->clientFactory->forTenant($tenant);
        [$systemArg, $messageArgs] = $this->cacheArguments($system, $messages, $promptCaching);
        $startedAt = microtime(true);
        $firstTokenMs = null;
        $accumulator = MessageAccumulator::forMessages();
        $maxOutput = AgentModel::OPUS === $model ? max($this->interactiveMaxTokens, self::OPUS_INTERACTIVE_MAX_TOKENS) : $this->interactiveMaxTokens;
        $reservation = $this->reserve($tenant, $model, $systemArg, $messageArgs, $tools, $maxOutput, $funding, $attribution);

        try {
            $stream = $client->messages->createStream(
                model: $model,
                maxTokens: $maxOutput,
                // @phpstan-ignore argument.type
                system: $systemArg,
                // @phpstan-ignore argument.type
                messages: $messageArgs,
                // @phpstan-ignore argument.type
                tools: $tools,
                outputConfig: \in_array($model, AgentModel::SELECTABLE, true) ? ['effort' => 'low'] : null,
                thinking: $this->thinking($model),
                requestOptions: [
                    'maxRetries' => null !== $this->reservations || 'cloud' === $funding ? 0 : $this->interactiveMaxRetries,
                    'timeout' => $this->interactiveTimeoutSeconds,
                ],
            );

            foreach ($stream as $event) {
                $accumulator->accumulate($event);
                if (!$event instanceof RawContentBlockDeltaEvent || !$event->delta instanceof TextDelta || '' === $event->delta->text) {
                    continue;
                }

                $firstTokenMs ??= $this->elapsedMs($startedAt);
                $onTextDelta($event->delta->text);
            }
        } catch (AuthenticationException|PermissionDeniedException) {
            $this->failReservation($tenant, $reservation, true);
            throw AgentUnavailableException::invalidProviderCredential();
        } catch (BadRequestException|RateLimitException $failure) {
            $this->failReservation($tenant, $reservation, true);
            throw $failure;
        } catch (Throwable $failure) {
            $this->failReservation($tenant, $reservation, false);
            throw $failure;
        }

        $durationMs = $this->elapsedMs($startedAt);
        $message = $accumulator->message();
        if (!$message instanceof Message) {
            throw new LogicException('Anthropic stream did not accumulate to a Messages API response.');
        }

        $response = $this->normalize($message, $durationMs, $firstTokenMs ?? $durationMs);
        $this->settle($tenant, $reservation, $model, $response, $attribution, $funding);

        return $response;
    }

    /**
     * @param string|list<array<string, mixed>> $system
     * @param list<array<string, mixed>>        $messages
     * @param list<array<string, mixed>>        $tools
     */
    private function reserve(Tenant $tenant, string $model, string|array $system, array $messages, array $tools, int $maxOutput, string $funding, ?UsageAttribution $attribution): ?Uuid
    {
        return $this->reservations?->reserve($tenant, $model, new AiRequestBudgetEstimator()->inputBound($system, $messages, $tools, $maxOutput), $maxOutput, $funding, $attribution);
    }

    private function settle(Tenant $tenant, ?Uuid $reservation, string $model, AgentLlmResponse $response, ?UsageAttribution $attribution, string $funding): void
    {
        if (null !== $reservation) {
            $this->reservations?->settle($tenant, $reservation, $model, $response, $attribution, $funding);
        } else {
            $this->ledger?->record($tenant, $model, $response, $attribution, $funding);
        }
    }

    private function failReservation(Tenant $tenant, ?Uuid $reservation, bool $confirmedUncharged): void
    {
        if (null !== $reservation) {
            $this->reservations?->fail($tenant, $reservation, $confirmedUncharged);
        }
    }

    private function thinking(string $model): ThinkingConfigBetweenTools|ThinkingConfigDisabled|null
    {
        return match ($model) {
            AgentModel::HAIKU => ThinkingConfigDisabled::with(),
            AgentModel::SONNET => ThinkingConfigBetweenTools::with(),
            default => null,
        };
    }

    private function normalize(Message $message, int $durationMs, int $ttftMs): AgentLlmResponse
    {
        $blocks = [];
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $blocks[] = ['type' => 'text', 'text' => $block->text];
            } elseif ($block instanceof ThinkingBlock) {
                $blocks[] = ['type' => 'thinking', 'thinking' => $block->thinking, 'signature' => $block->signature];
            } elseif ($block instanceof RedactedThinkingBlock) {
                $blocks[] = ['type' => 'redacted_thinking', 'data' => $block->data];
            } elseif ($block instanceof ToolUseBlock) {
                // Stream accumulation can retain `input` as the raw JSON
                // object. In that case Anthropic SDK deliberately unsets the
                // typed property and requires ArrayAccess; reading
                // `$block->input` throws "input property is overridden".
                $blocks[] = [
                    'type' => 'tool_use',
                    'id' => $block->id,
                    'name' => $block->name,
                    'input' => $this->normalizeToolInput($block['input']),
                ];
            }
        }

        return new AgentLlmResponse(
            stopReason: $message->stopReason ?? AgentLlmResponse::STOP_END_TURN,
            contentBlocks: $blocks,
            inputTokens: $message->usage->inputTokens,
            outputTokens: $message->usage->outputTokens,
            cacheReadTokens: $message->usage->cacheReadInputTokens ?? 0,
            cacheCreationTokens: $message->usage->cacheCreationInputTokens ?? 0,
            durationMs: $durationMs,
            ttftMs: $ttftMs,
            providerMessageId: $message->id,
        );
    }

    /** @return array<string, mixed> */
    private function normalizeToolInput(mixed $input): array
    {
        $normalized = $this->normalizeJsonValue($input);
        if (!\is_array($normalized)) {
            return [];
        }

        $object = [];
        foreach ($normalized as $key => $value) {
            if (\is_string($key)) {
                $object[$key] = $value;
            }
        }

        return $object;
    }

    private function normalizeJsonValue(mixed $value): mixed
    {
        if (\is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!\is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $nested) {
            $value[$key] = $this->normalizeJsonValue($nested);
        }

        return $value;
    }

    /**
     * Keep the system/tools prefix byte-stable across runs and retain two
     * rolling transcript breakpoints so the previous turn remains a cache
     * hit while the newest turn extends the cache.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return array{0: string|list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function cacheArguments(string $system, array $messages, bool $enabled): array
    {
        if (!$enabled) {
            return [$system, $messages];
        }

        $systemArg = [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]];
        $userIndexes = [];
        foreach ($messages as $index => &$message) {
            $content = $message['content'] ?? null;
            if (!\is_array($content)) {
                continue;
            }
            foreach ($content as &$block) {
                if (\is_array($block)) {
                    unset($block['cache_control']);
                    unset($block['cacheControl']);
                }
            }
            unset($block);
            $message['content'] = $content;
            if ('user' === ($message['role'] ?? null) && [] !== $content) {
                $userIndexes[] = $index;
            }
        }
        unset($message);

        foreach (array_slice($userIndexes, -2) as $messageIndex) {
            $content = $messages[$messageIndex]['content'];
            if (!\is_array($content) || [] === $content) {
                continue;
            }
            $lastIndex = array_key_last($content);
            if (\is_array($content[$lastIndex])) {
                $content[$lastIndex]['cacheControl'] = ['type' => 'ephemeral'];
                $messages[$messageIndex]['content'] = $content;
            }
        }

        return [$systemArg, $messages];
    }

    private function elapsedMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }
}
