<?php

declare(strict_types=1);

namespace App\Identity\Contracts\Byok;

final class AgentModel
{
    public const string HAIKU = 'claude-haiku-5-5';
    public const string SONNET = 'claude-sonnet-5-5';
    public const string OPUS = 'claude-opus-5-5';

    public const array SELECTABLE = [self::HAIKU, self::SONNET, self::OPUS];

    /** Upgrade saved overrides and accept the same IDs from older admin clients. */
    public static function currentId(?string $model): ?string
    {
        return match ($model) {
            'claude-haiku-4-5', 'claude-haiku-4-5-20251001' => self::HAIKU,
            'claude-sonnet-4-6' => self::SONNET,
            'claude-opus-4-8' => self::OPUS,
            default => $model,
        };
    }
}
