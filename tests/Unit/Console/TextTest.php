<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Console;

use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class TextTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function dangerousCharacters(): array
    {
        return [
            'nul' => ["\x00"],
            'escape' => ["\x1b"],
            'newline' => ["\n"],
            'delete' => ["\x7f"],
            'c1 control (csi)' => ["\u{9b}"],
            'c1 first' => ["\u{80}"],
            'c1 last' => ["\u{9f}"],
            'bidi override' => ["\u{202E}"],
            'bidi embedding' => ["\u{202A}"],
            'bidi isolate' => ["\u{2066}"],
            'bidi pop isolate' => ["\u{2069}"],
        ];
    }

    #[DataProvider('dangerousCharacters')]
    public function testSafeReplacesControlAndBidiCharacters(string $character): void
    {
        self::assertSame('a?b', Text::safe("a{$character}b"));
        self::assertSame('a?b', Text::plain("a{$character}b"));
    }

    public function testOrdinaryAndNonAsciiTextSurvives(): void
    {
        self::assertSame("caf\u{e9} \u{65e5}\u{672c} \u{a0}", Text::plain("caf\u{e9} \u{65e5}\u{672c} \u{a0}"));
    }

    public function testSafeEscapesConsoleMarkupButPlainDoesNot(): void
    {
        self::assertSame('\\<error\\>x\\</error\\>', Text::safe('<error>x</error>'));
        self::assertSame('<error>x</error>', Text::plain('<error>x</error>'));
    }

    public function testInvalidUtf8FallsBackToPrintableAscii(): void
    {
        self::assertSame('a?b', Text::plain("a\xffb"));
        self::assertSame('a??b?', Text::plain("a\u{e9}b\x85"));
    }
}
