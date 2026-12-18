<?php

declare(strict_types=1);

namespace App\Tests\Unit\Agent;

use App\Agent\Application\Cost\AiPublicUsage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

final class AiPublicUsageTest extends TestCase
{
    #[Test]
    public function nestedLlmCostsAreConvertedWithoutChangingOtherToolData(): void
    {
        $raw = ['llm_usage' => ['cost_usd' => '0.002', 'input_tokens' => 80], 'value' => 'Description'];
        $expected = ['llm_usage' => ['input_tokens' => 80, 'billing_tokens' => 1000], 'value' => 'Description'];
        self::assertSame($expected, AiPublicUsage::toolResult($raw));
        self::assertSame(['llm_usage' => ['billing_tokens' => 0]], AiPublicUsage::toolResult(['llm_usage' => ['cost_usd' => 'invalid']]));
        $blocks = [['type' => 'text', 'text' => 'Hello'], ['type' => 'tool_result', 'content' => 'ordinary content'], ['type' => 'tool_result', 'content' => json_encode($raw, JSON_THROW_ON_ERROR)], 'untouched'];
        $result = AiPublicUsage::messageContent($blocks);
        self::assertSame($blocks[0], $result[0]);
        self::assertSame($blocks[1], $result[1]);
        self::assertSame(['type' => 'tool_result', 'content' => json_encode($expected, JSON_THROW_ON_ERROR)], $result[2]);
        self::assertSame('untouched', $result[3]);
    }
}
