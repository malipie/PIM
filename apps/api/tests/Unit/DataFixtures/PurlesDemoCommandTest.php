<?php

declare(strict_types=1);

namespace App\Tests\Unit\DataFixtures;

use App\DataFixtures\Demo\PurlesDemoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PurlesDemoCommandTest extends TestCase
{
    /** @return iterable<string, array{string, string|false, bool}> */
    public static function scopes(): iterable
    {
        yield 'hosted instance' => ['purles', 'purles', true];
        yield 'self-hosted instance' => ['purles-demo', 'purles-demo', true];
        yield 'mismatched dedicated instances' => ['purles', 'purles-demo', false];
        yield 'other tenant requested' => ['harmon', 'purles', false];
        yield 'ordinary instance' => ['harmon', 'harmon', false];
        yield 'missing instance identity' => ['purles', false, false];
    }

    #[DataProvider('scopes')]
    public function testScopeMustMatchTheDedicatedInstance(string $requested, string|false $instance, bool $allowed): void
    {
        self::assertSame($allowed, PurlesDemoCommand::allowsScope($requested, $instance));
    }
}
