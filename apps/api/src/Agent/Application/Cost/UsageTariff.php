<?php

declare(strict_types=1);

namespace App\Agent\Application\Cost;

use App\Agent\Application\Llm\AgentLlmResponse;
use InvalidArgumentException;

/**
 * Rates in picodollars per provider token. One billing token corresponds
 * to two microdollars (the reference input rate of the Sonnet tier).
 * Store millionths of a billing token so cache hits and small calls retain
 * their fractional usage without per-request whole-token rounding.
 */
final readonly class UsageTariff
{
    public const string VERSION = '2026-12-18-v1';
    public const int TOKEN_SCALE = 1_000_000;

    public function __construct(
        public int $input,
        public int $output,
        public int $cacheRead,
        public int $cacheCreation,
        public string $version = self::VERSION,
    ) {
    }

    /** @param array<string, mixed> $snapshot */
    public static function fromSnapshot(array $snapshot): self
    {
        $version = $snapshot['version'] ?? null;
        if (!\is_string($version) || '' === $version || \strlen($version) > 32) {
            throw new InvalidArgumentException('A valid tariff version is required.');
        }
        $rates = [];
        foreach (['input', 'output', 'cache_read', 'cache_creation'] as $name) {
            $value = $snapshot[$name] ?? null;
            if (!\is_int($value) || $value < 0 || $value > 1_000_000_000) {
                throw new InvalidArgumentException('Invalid provider tariff rate.');
            }
            $rates[] = $value;
        }

        return new self($rates[0], $rates[1], $rates[2], $rates[3], $version);
    }

    /** @return array{input: int, output: int, cache_read: int, cache_creation: int, version: string} */
    public function snapshot(): array
    {
        return $this->rates() + ['version' => $this->version];
    }

    public static function fromRates(float $input, float $output, float $cacheReadMultiplier): self
    {
        return new self(
            (int) round($input * self::TOKEN_SCALE),
            (int) round($output * self::TOKEN_SCALE),
            (int) round($input * $cacheReadMultiplier * self::TOKEN_SCALE),
            (int) round($input * 1.25 * self::TOKEN_SCALE),
        );
    }

    public function picoUsd(AgentLlmResponse $response): int
    {
        return $response->inputTokens * $this->input
            + $response->outputTokens * $this->output
            + $response->cacheReadTokens * $this->cacheRead
            + $response->cacheCreationTokens * $this->cacheCreation;
    }

    public function billingMicrotokens(AgentLlmResponse $response): int
    {
        return intdiv($this->picoUsd($response) + 1, 2);
    }

    public function maximumBillingMicrotokens(int $inputBound, int $maxOutput): int
    {
        $inputRate = max($this->input, $this->cacheRead, $this->cacheCreation);

        return intdiv($inputBound * $inputRate + $maxOutput * $this->output + 1, 2);
    }

    public static function wholeTokens(int $microtokens): int
    {
        return intdiv($microtokens + self::TOKEN_SCALE - 1, self::TOKEN_SCALE);
    }

    /** @return array{input: int, output: int, cache_read: int, cache_creation: int} */
    public function rates(): array
    {
        return ['input' => $this->input, 'output' => $this->output, 'cache_read' => $this->cacheRead, 'cache_creation' => $this->cacheCreation];
    }
}
