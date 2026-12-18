<?php

declare(strict_types=1);

namespace App\Agent\Domain\Exception;

use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * AGENT-P3-02 (#1962) — approve is only legal on a run that is
 * awaiting_approval with a materialized batch. Renders as a 409 problem
 * document via the shared RFC 7807 listener.
 */
final class ApprovalConflictException extends RuntimeException implements HttpExceptionInterface
{
    public static function wrongStatus(string $status): self
    {
        return new self(\sprintf('Only a run awaiting approval can be approved; this run is "%s".', $status));
    }

    public static function noBatch(): self
    {
        return new self('This run has no materialized pending-change batch to approve.');
    }

    public static function nothingToCommit(): self
    {
        return new self('The pending batch had no accepted rows to commit (already decided or expired).');
    }

    public static function cannotReject(string $status): self
    {
        return new self(\sprintf('Only a run awaiting approval can be rejected; this run is "%s".', $status));
    }

    public static function cannotCancel(string $status): self
    {
        return new self(\sprintf('A run in status "%s" cannot be cancelled.', $status));
    }

    public static function cannotFinishBulk(): self
    {
        return new self('Only an active bulk run with completed proposals can finish early.');
    }

    public static function cannotRollback(string $status): self
    {
        return new self(\sprintf('Only a committed (done) run can be rolled back; this run is "%s".', $status));
    }

    public function getStatusCode(): int
    {
        return 409;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return [];
    }
}
