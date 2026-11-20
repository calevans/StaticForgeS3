<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Manifest;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ManifestEntryTest extends TestCase
{
    private const HASH_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const HASH_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /**
     * @return array<string, mixed>
     */
    private static function data(): array
    {
        return [
            'size' => 10,
            'sha256' => self::HASH_A,
            'source_sha256' => self::HASH_B,
            'type' => 'audio/mpeg',
        ];
    }

    public function testFromArrayReadsAllFields(): void
    {
        $entry = ManifestEntry::fromArray('a.mp3', self::data() + ['duration' => '00:01:00']);

        self::assertSame(10, $entry->size);
        self::assertSame(self::HASH_A, $entry->sha256);
        self::assertSame(self::HASH_B, $entry->sourceSha256);
        self::assertSame('audio/mpeg', $entry->type);
        self::assertSame('00:01:00', $entry->duration);
    }

    public function testDurationIsOptionalAndOmittedFromToArray(): void
    {
        $entry = ManifestEntry::fromArray('a.mp3', self::data());

        self::assertNull($entry->duration);
        self::assertArrayNotHasKey('duration', $entry->toArray());
    }

    public function testToArrayRoundTripsThroughFromArray(): void
    {
        $data = self::data() + ['duration' => '00:50:12'];

        self::assertSame($data, ManifestEntry::fromArray('a.mp3', $data)->toArray());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptableDurationProvider(): array
    {
        return ['seconds' => ['2700'], 'minutes' => ['45:10'], 'hours' => ['1:05:09'], 'padded' => ['00:01:00']];
    }

    #[DataProvider('acceptableDurationProvider')]
    public function testDurationFormatsThePodcastPackageProducesAreAccepted(string $duration): void
    {
        self::assertTrue(ManifestEntry::isValidDuration($duration));
        $entry = ManifestEntry::fromArray('a.mp3', self::data() + ['duration' => $duration]);

        self::assertSame($duration, $entry->duration);
    }

    public function testTypesWithPlusDotAndMixedCaseAreAccepted(): void
    {
        foreach (['audio/mpeg', 'application/vnd.apple.mpegurl', 'image/svg+xml', 'Audio/MPEG'] as $type) {
            self::assertSame($type, ManifestEntry::fromArray('a.mp3', ['type' => $type] + self::data())->type);
        }
    }

    public function testZeroSizeIsAllowed(): void
    {
        self::assertSame(0, ManifestEntry::fromArray('a.mp3', ['size' => 0] + self::data())->size);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidFieldProvider(): array
    {
        return [
            'size missing' => ['size', null],
            'size negative' => ['size', -1],
            'size string' => ['size', '10'],
            'size float' => ['size', 1.5],
            'sha256 missing' => ['sha256', null],
            'sha256 short' => ['sha256', 'abc'],
            'sha256 uppercase' => ['sha256', strtoupper(self::HASH_A)],
            'sha256 non-hex' => ['sha256', str_repeat('z', 64)],
            'sha256 int' => ['sha256', 5],
            'source_sha256 missing' => ['source_sha256', null],
            'source_sha256 short' => ['source_sha256', 'abc'],
            'type missing' => ['type', null],
            'type empty' => ['type', ''],
            'type int' => ['type', 5],
            'type without slash' => ['type', 'audio'],
            'type with markup' => ['type', 'audio/<script>'],
            'type with space' => ['type', 'audio/mpeg; charset=utf-8'],
            'type with newline' => ['type', "audio/mpeg\n"],
            'duration int' => ['duration', 5],
            'duration array' => ['duration', ['x']],
            'duration markup' => ['duration', '<b>1</b>'],
            'duration letters' => ['duration', 'long'],
            'duration four parts' => ['duration', '1:2:3:4'],
            'duration long seconds' => ['duration', '1:234'],
            'duration negative' => ['duration', '-1'],
            'duration newline' => ['duration', "12:34\n"],
            'duration empty' => ['duration', ''],
        ];
    }

    #[DataProvider('invalidFieldProvider')]
    public function testFromArrayRejectsInvalidFieldNamingPathAndField(string $field, mixed $value): void
    {
        $data = self::data();
        if ($value === null) {
            unset($data[$field]);
        } else {
            $data[$field] = $value;
        }

        try {
            ManifestEntry::fromArray('assets/x.mp3', $data);
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('assets/x.mp3', $e->getMessage());
            self::assertStringContainsString($field, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string|false, string}>
     */
    public static function servableTypeProvider(): array
    {
        $fallback = 'application/octet-stream';

        return [
            'audio kept' => ['audio/mpeg', 'audio/mpeg'],
            'video kept' => ['video/mp4', 'video/mp4'],
            'image kept' => ['image/png', 'image/png'],
            'detection failed' => [false, $fallback],
            'empty' => ['', $fallback],
            'text plain' => ['text/plain', $fallback],
            'text html' => ['text/html', $fallback],
            'xhtml' => ['application/xhtml+xml', $fallback],
            'xml' => ['application/xml', $fallback],
            'svg' => ['image/svg+xml', $fallback],
            'upper case html' => ['Application/X-HTML', $fallback],
            'no slash' => ['audio', $fallback],
            'parameters' => ['audio/mpeg; charset=x', $fallback],
            'markup' => ['audio/<b>', $fallback],
            'newline' => ["audio/mpeg\n", $fallback],
        ];
    }

    #[DataProvider('servableTypeProvider')]
    public function testServableTypeFallsBackForAnythingBrowsersRenderOrTheManifestWouldReject(
        string|false $detected,
        string $expected,
    ): void {
        $type = ManifestEntry::servableType($detected);

        self::assertSame($expected, $type);
        $data = self::data();
        $data['type'] = $type;
        self::assertSame($type, ManifestEntry::fromArray('a.mp3', $data)->type);
    }
}
