<?php

declare(strict_types=1);

namespace App\Agent\Application\Cost;

/** Token-only presentation of legacy run accounting and nested tool usage. */
final class AiPublicUsage
{
    public static function legacyTokens(string|float $usd): int
    {
        return (int) ceil((float) $usd * 500_000);
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    public static function toolResult(array $result): array
    {
        $usage = $result['llm_usage'] ?? null;
        if (\is_array($usage) && array_key_exists('cost_usd', $usage)) {
            $cost = $usage['cost_usd'];
            $usage['billing_tokens'] = is_numeric($cost) ? self::legacyTokens((string) $cost) : 0;
            unset($usage['cost_usd']);
            $result['llm_usage'] = $usage;
        }

        return $result;
    }

    /**
     * @param array<int|string, mixed> $content
     *
     * @return array<int|string, mixed>
     */
    public static function messageContent(array $content): array
    {
        foreach ($content as &$block) {
            if (!\is_array($block) || 'tool_result' !== ($block['type'] ?? null) || !\is_string($block['content'] ?? null)) {
                continue;
            }
            $decoded = json_decode($block['content'], true);
            if (!\is_array($decoded) || !isset($decoded['llm_usage'])) {
                continue;
            }
            /** @var array<string, mixed> $decoded */
            $clean = self::toolResult($decoded);
            $encoded = json_encode($clean);
            if (false !== $encoded) {
                $block['content'] = $encoded;
            }
        }
        unset($block);

        return $content;
    }
}
