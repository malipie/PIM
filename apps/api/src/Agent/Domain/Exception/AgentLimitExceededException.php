<?php

declare(strict_types=1);

namespace App\Agent\Domain\Exception;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * AGENT-P1-04 (#1956) — a hard usage limit (architecture 8.5) was hit.
 * Renders as a 429 problem document via the shared RFC 7807 listener;
 * daily/monthly windows reset at midnight UTC (the kill-switch).
 */
final class AgentLimitExceededException extends RuntimeException implements HttpExceptionInterface
{
    public function __construct(string $message, public readonly ?DateTimeImmutable $retryAt = null)
    {
        parent::__construct($message);
    }

    public static function budget(?DateTimeImmutable $retryAt): self
    {
        return new self('AI token allowance is temporarily insufficient for this request.', $retryAt ?? new DateTimeImmutable('+5 minutes'));
    }

    public static function concurrency(): self
    {
        return new self('Too many AI requests are in progress. Try again shortly.', new DateTimeImmutable('+1 minute'));
    }

    public static function contextLimit(int $input, int $output): self
    {
        return new self(\sprintf('AI request context exceeds the limit of %d input or %d output tokens.', $input, $output));
    }

    public static function toolCallsPerHour(int $limit): self
    {
        return new self(\sprintf('Agent limit reached: %d tool calls per hour per user. Try again later.', $limit), new DateTimeImmutable('+1 hour'));
    }

    public static function tokensPerDay(int $limit): self
    {
        return new self(\sprintf('Agent limit reached: %d tokens per day per user. The agent is disabled until midnight UTC.', $limit), new DateTimeImmutable('tomorrow', new DateTimeZone('UTC')));
    }

    public static function costPerDay(float $limitUsd): self
    {
        return new self(\sprintf('Agent limit reached: %d billing tokens per day per tenant. The agent is disabled until midnight UTC.', (int) ($limitUsd * 500_000)));
    }

    public static function costPerMonth(float $limitUsd): self
    {
        return new self(\sprintf('Agent limit reached: %d billing tokens per month per tenant. The agent is disabled until the end of the month (UTC).', (int) ($limitUsd * 500_000)));
    }

    public function getStatusCode(): int
    {
        return 429;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return null === $this->retryAt ? [] : ['Retry-After' => (string) max(1, $this->retryAt->getTimestamp() - time())];
    }
}
