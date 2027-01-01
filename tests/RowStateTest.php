<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Telaen;

/** The marks beside a message in a list */
class RowStateTest extends TestCase
{
    /** @return array<string, array{bool, string[], string}> */
    public static function states(): array
    {
        return [
            'unread' => [true, [], 'unread'],
            'read' => [false, ['seen'], 'read'],
            'answered' => [false, ['seen', 'answered'], 'answered'],
            'forwarded' => [false, ['seen', 'forwarded'], 'forwarded'],
            'answered and forwarded' => [false, ['seen', 'forwarded', 'answered'], 'answered'],
            'answered, then marked unread' => [true, ['answered'], 'unread'],
            'forwarded, then marked unread' => [true, ['forwarded'], 'unread'],
        ];
    }

    #[DataProvider('states')]
    public function testStatus(bool $unread, array $flags, string $expected): void
    {
        $t = new Telaen();
        $stored = strtoupper(implode(' ', array_map(fn ($flag) => $t->flags[$flag], $flags)));
        $this->assertSame($expected, $t->rowState(self::msg(['unread' => $unread, 'flags' => $stored]))['status']);
    }

    /** @return array<string, array{mixed, string}> */
    public static function priorities(): array
    {
        return [
            'zero' => [0, ''],
            'one' => [1, 'high'],
            'two' => [2, 'high'],
            'three' => [3, ''],
            'four' => [4, 'low'],
            'five' => [5, 'low'],
            'as text' => ['1', 'high'],
            'with a word' => ['5 (Lowest)', 'low'],
            'a word' => ['urgent', ''],
            'none' => [null, ''],
        ];
    }

    #[DataProvider('priorities')]
    public function testPriority(mixed $priority, string $expected): void
    {
        $this->assertSame($expected, (new Telaen())->rowState(self::msg(['headers' => ['priority' => $priority]]))['priority']);
    }

    public function testAttachment(): void
    {
        $t = new Telaen();
        $this->assertSame(['status' => 'read', 'attach' => true, 'priority' => ''], $t->rowState(self::msg(['attach' => 1])));
        $this->assertFalse($t->rowState(self::msg(['attach' => 0]))['attach']);
    }

    private static function msg(array $with): array
    {
        return $with + ['unread' => false, 'flags' => '', 'attach' => false, 'headers' => []];
    }
}
