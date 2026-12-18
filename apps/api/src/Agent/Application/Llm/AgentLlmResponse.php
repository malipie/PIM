<?php

declare(strict_types=1);

namespace App\Agent\Application\Llm;

/**
 * AGENT-P1-03 (#1955) — provider-agnostic view of one model turn.
 *
 * `contentBlocks` uses the Anthropic wire shape as plain arrays:
 * Text and tool calls are persisted. Signed thinking blocks are also
 * echoed back during tool use and stay in the current dispatch only.
 *
 * @phpstan-type ContentBlock array<string, mixed>
 */
final readonly class AgentLlmResponse
{
    public const string STOP_TOOL_USE = 'tool_use';
    public const string STOP_END_TURN = 'end_turn';
    public const string STOP_REFUSAL = 'refusal';
    public const string STOP_MAX_TOKENS = 'max_tokens';

    /**
     * @param list<array<string, mixed>> $contentBlocks
     * @param int                        $cacheReadTokens     tokens served from the prompt cache
     * @param int                        $cacheCreationTokens tokens written to the prompt cache
     */
    public function __construct(
        public string $stopReason,
        public array $contentBlocks,
        public int $inputTokens,
        public int $outputTokens,
        public int $cacheReadTokens = 0,
        public int $cacheCreationTokens = 0,
        public int $durationMs = 0,
        public int $ttftMs = 0,
        public ?string $providerMessageId = null,
    ) {
    }

    public function isIncomplete(): bool
    {
        return \in_array($this->stopReason, [self::STOP_REFUSAL, self::STOP_MAX_TOKENS], true);
    }

    /** @return list<array<string, mixed>> */
    public function visibleBlocks(): array
    {
        return array_values(array_filter(
            $this->contentBlocks,
            static fn (array $block): bool => \in_array($block['type'] ?? null, ['text', 'tool_use'], true),
        ));
    }

    /**
     * @return list<array{id: string, name: string, input: array<string, mixed>}>
     */
    public function toolUses(): array
    {
        $uses = [];
        foreach ($this->contentBlocks as $block) {
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }
            $id = $block['id'] ?? null;
            $name = $block['name'] ?? null;
            if (!\is_string($id) || !\is_string($name)) {
                continue;
            }
            /** @var array<string, mixed> $input */
            $input = \is_array($block['input'] ?? null) ? $block['input'] : [];
            $uses[] = ['id' => $id, 'name' => $name, 'input' => $input];
        }

        return $uses;
    }
}
