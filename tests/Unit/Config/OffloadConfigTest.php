<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Config;

use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class OffloadConfigTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function designationProvider(): array
    {
        return [
            'designated extension' => ['assets/a.mp3', true],
            'extension is case-insensitive' => ['assets/A.MP3', true],
            'second designated extension' => ['b.mp4', true],
            'other extension' => ['assets/a.jpg', false],
            'no extension' => ['assets/mp3', false],
            'extension only as directory' => ['mp3/readme', false],
            'dotfile named like the extension' => ['assets/.mp3', false],
            'hidden file with designated extension' => ['assets/.draft.mp3', false],
        ];
    }

    #[DataProvider('designationProvider')]
    public function testIsDesignatedMatchesExtensionCaseInsensitively(string $path, bool $expected): void
    {
        $config = new OffloadConfig(['mp3', 'mp4'], 'https://m.example.com', '', null);

        self::assertSame($expected, $config->isDesignated($path));
    }

    public function testKeyForReturnsPathWhenPrefixEmpty(): void
    {
        $config = new OffloadConfig(['mp3'], 'https://m.example.com', '', null);

        self::assertSame('assets/a.mp3', $config->keyFor('assets/a.mp3'));
    }

    public function testKeyForPrependsPrefixWithForwardSlash(): void
    {
        $config = new OffloadConfig(['mp3'], 'https://m.example.com', 'my-site/media', null);

        self::assertSame('my-site/media/assets/a.mp3', $config->keyFor('assets/a.mp3'));
    }

    public function testUrlForJoinsPublicUrlAndKey(): void
    {
        $config = new OffloadConfig(['mp3'], 'https://m.example.com', 'my-site', null);

        self::assertSame('https://m.example.com/my-site/assets/a.mp3', $config->urlFor('assets/a.mp3'));
    }

    public function testUrlForEncodesEachSegmentButKeepsSlashes(): void
    {
        $config = new OffloadConfig(['mp3'], 'https://m.example.com', 'my site', null);

        self::assertSame(
            'https://m.example.com/my%20site/a%20b/c%2Bd%23e%3F.mp3',
            $config->urlFor('a b/c+d#e?.mp3')
        );
    }
}
