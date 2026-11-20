<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Manifest;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MediaManifestTest extends TestCase
{
    private const HASH = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    private string $dir;
    private string $file;
    private ManifestLocation $location;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sf3-manifest-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
        $this->file = $this->dir . '/' . MediaManifest::FILENAME;
        $this->location = new ManifestLocation('bkt', null, 'site');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path) && !in_array(basename($path), ['.', '..'], true)) {
                rmdir($path);
            }
        }
        rmdir($this->dir);
    }

    private function entry(int $size = 5, ?string $duration = null): ManifestEntry
    {
        return new ManifestEntry($size, self::HASH, self::HASH, 'audio/mpeg', $duration);
    }

    /**
     * @param array<string, mixed> $override
     */
    private function writeJson(array $override = []): void
    {
        $data = $override + [
            'version' => 1,
            'location' => ['bucket' => 'bkt', 'endpoint' => null, 'prefix' => 'site'],
            'objects' => [],
            'retired' => [],
        ];
        file_put_contents($this->file, json_encode($data));
    }

    /**
     * @return array<string, mixed>
     */
    private static function entryData(): array
    {
        return ['size' => 1, 'sha256' => self::HASH, 'source_sha256' => self::HASH, 'type' => 'audio/mpeg'];
    }

    private function load(?ManifestLocation $location = null): MediaManifest
    {
        return MediaManifest::load($this->file, $location ?? $this->location);
    }

    /**
     * @return list<string>
     */
    private function dirListing(): array
    {
        return array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
    }

    public function testMissingFileYieldsEmptyManifest(): void
    {
        $manifest = $this->load();

        self::assertSame([], $manifest->objects());
        self::assertSame([], $manifest->retired());
        self::assertFalse($manifest->has('a.mp3'));
        self::assertNull($manifest->get('a.mp3'));
    }

    public function testSaveThenLoadRoundTripsObjectsAndRetired(): void
    {
        $manifest = $this->load();
        $manifest->put('assets/a.mp3', $this->entry(5, '00:01:02'));
        $manifest->put('assets/b.mp3', $this->entry(7));
        $manifest->put('assets/old.mp3', $this->entry(9));
        $manifest->retire('assets/old.mp3');
        $manifest->save();

        $reloaded = $this->load();

        self::assertSame(['assets/a.mp3', 'assets/b.mp3'], array_keys($reloaded->objects()));
        self::assertEquals($this->entry(5, '00:01:02'), $reloaded->get('assets/a.mp3'));
        self::assertEquals($this->entry(7), $reloaded->get('assets/b.mp3'));
        self::assertSame(['assets/old.mp3'], $reloaded->retired());
        self::assertTrue($reloaded->has('assets/a.mp3'));
        self::assertFalse($reloaded->has('assets/old.mp3'));
    }

    public function testSaveLeavesNoTemporaryFileBehind(): void
    {
        $manifest = $this->load();
        $manifest->put('a.mp3', $this->entry());
        $manifest->save();
        $manifest->save();

        self::assertSame([MediaManifest::FILENAME], $this->dirListing());
    }

    public function testSaveReplacesExistingFileWithoutLeavingTemporaryFile(): void
    {
        $this->writeJson();
        $manifest = $this->load();
        $manifest->put('a.mp3', $this->entry());
        $manifest->save();

        self::assertSame([MediaManifest::FILENAME], $this->dirListing());
        self::assertTrue($this->load()->has('a.mp3'));
    }

    public function testSavedJsonIsPrettyPrintedWithUnescapedSlashesAndTrailingNewline(): void
    {
        $manifest = $this->load();
        $manifest->put('assets/a.mp3', $this->entry());
        $manifest->save();

        $json = (string) file_get_contents($this->file);

        self::assertStringEndsWith("}\n", $json);
        self::assertStringContainsString("\n    \"version\": 1", $json);
        self::assertStringContainsString('"assets/a.mp3"', $json);
        self::assertStringNotContainsString('\\/', $json);
    }

    public function testSavedObjectsAndRetiredAreSorted(): void
    {
        $manifest = $this->load();
        foreach (['z.mp3', 'a/b.mp3', 'a.mp3', 'm.mp3', 'x.mp3', 'y.mp3'] as $path) {
            $manifest->put($path, $this->entry());
        }
        $manifest->retire('z.mp3');
        $manifest->retire('m.mp3');
        $manifest->retire('a.mp3');
        $manifest->save();

        $data = json_decode((string) file_get_contents($this->file), true);

        self::assertIsArray($data);
        self::assertSame(['a/b.mp3', 'x.mp3', 'y.mp3'], array_keys($data['objects']));
        self::assertSame(['a.mp3', 'm.mp3', 'z.mp3'], $data['retired']);
    }

    public function testEmptyObjectsSerialiseAsJsonObjectNotList(): void
    {
        $this->load()->save();

        self::assertStringContainsString('"objects": {}', (string) file_get_contents($this->file));
        self::assertStringContainsString('"retired": []', (string) file_get_contents($this->file));
    }

    public function testFirstSaveAdoptsConfiguredLocation(): void
    {
        $manifest = MediaManifest::load($this->file, new ManifestLocation('b2', 'https://e', 'pre'));
        $manifest->save();

        $data = json_decode((string) file_get_contents($this->file), true);

        self::assertIsArray($data);
        self::assertSame(['bucket' => 'b2', 'endpoint' => 'https://e', 'prefix' => 'pre'], $data['location']);
        self::assertSame(1, $data['version']);
    }

    public function testMatchingLocationLoads(): void
    {
        $this->writeJson();

        self::assertSame([], $this->load()->objects());
    }

    /**
     * @return array<string, array{ManifestLocation}>
     */
    public static function mismatchProvider(): array
    {
        return [
            'bucket' => [new ManifestLocation('other', null, 'site')],
            'endpoint' => [new ManifestLocation('bkt', 'https://e', 'site')],
            'prefix' => [new ManifestLocation('bkt', null, 'other')],
        ];
    }

    #[DataProvider('mismatchProvider')]
    public function testLocationMismatchThrowsNamingBothLocationsAndLeavesTheFileAlone(
        ManifestLocation $configured
    ): void {
        $this->writeJson();
        $before = file_get_contents($this->file);

        try {
            $this->load($configured);
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString($this->location->describe(), $e->getMessage());
            self::assertStringContainsString($configured->describe(), $e->getMessage());
            self::assertSame($before, file_get_contents($this->file));
            self::assertSame([MediaManifest::FILENAME], $this->dirListing());
        }
    }

    public function testMalformedJsonThrowsOffloadException(): void
    {
        file_put_contents($this->file, '{"version": 1,');

        $this->expectException(OffloadException::class);
        $this->load();
    }

    public function testEmptyFileThrowsOffloadException(): void
    {
        file_put_contents($this->file, '');

        $this->expectException(OffloadException::class);
        $this->load();
    }

    public function testDirectoryInPlaceOfFileThrowsOffloadException(): void
    {
        mkdir($this->file);

        try {
            $this->expectException(OffloadException::class);
            $this->load();
        } finally {
            rmdir($this->file);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wrongShapeProvider(): array
    {
        $entry = '{"size":1,"sha256":"' . self::HASH . '","source_sha256":"' . self::HASH . '","type":"a/b"}';
        $loc = '"location":{"bucket":"bkt","endpoint":null,"prefix":"site"}';

        return [
            'top level scalar' => ['5'],
            'top level list' => ['[]'],
            'missing version' => ['{' . $loc . ',"objects":{},"retired":[]}'],
            'wrong version' => ['{"version":2,' . $loc . ',"objects":{},"retired":[]}'],
            'string version' => ['{"version":"1",' . $loc . ',"objects":{},"retired":[]}'],
            'missing location' => ['{"version":1,"objects":{},"retired":[]}'],
            'location not an object' => ['{"version":1,"location":"x","objects":{},"retired":[]}'],
            'location bucket not string' => [
                '{"version":1,"location":{"bucket":1,"endpoint":null,"prefix":""},"objects":{},"retired":[]}',
            ],
            'location prefix missing' => [
                '{"version":1,"location":{"bucket":"b","endpoint":null},"objects":{},"retired":[]}',
            ],
            'location endpoint not string' => [
                '{"version":1,"location":{"bucket":"b","endpoint":5,"prefix":""},"objects":{},"retired":[]}',
            ],
            'objects missing' => ['{"version":1,' . $loc . ',"retired":[]}'],
            'objects scalar' => ['{"version":1,' . $loc . ',"objects":"x","retired":[]}'],
            'object entry scalar' => ['{"version":1,' . $loc . ',"objects":{"a.mp3":5},"retired":[]}'],
            'object entry bad field' => [
                '{"version":1,' . $loc . ',"objects":{"a.mp3":{"size":"x"}},"retired":[]}',
            ],
            'retired missing' => ['{"version":1,' . $loc . ',"objects":{}}'],
            'retired object' => ['{"version":1,' . $loc . ',"objects":{},"retired":{"a":"b.mp3"}}'],
            'retired scalar' => ['{"version":1,' . $loc . ',"objects":{},"retired":"a.mp3"}'],
            'retired non-string member' => ['{"version":1,' . $loc . ',"objects":{},"retired":[5]}'],
            'overlap objects and retired' => [
                '{"version":1,' . $loc . ',"objects":{"a.mp3":' . $entry . '},"retired":["a.mp3"]}',
            ],
        ];
    }

    #[DataProvider('wrongShapeProvider')]
    public function testWrongShapeThrowsOffloadException(string $json): void
    {
        file_put_contents($this->file, $json);

        $this->expectException(OffloadException::class);
        $this->load();
    }

    public function testOverlapBetweenObjectsAndRetiredNamesThePath(): void
    {
        $this->writeJson(['objects' => ['a.mp3' => self::entryData()], 'retired' => ['a.mp3']]);

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('a.mp3');
        $this->load();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostileKeyProvider(): array
    {
        return [
            'dot dot segment' => ['a/../b.mp3'],
            'leading dot dot' => ['../b.mp3'],
            'dot segment' => ['a/./b.mp3'],
            'only dot dot' => ['..'],
            'leading slash' => ['/etc/passwd'],
            'backslash' => ['a\\b.mp3'],
            'control char' => ["a\x01b.mp3"],
            'newline' => ["a\nb.mp3"],
            'nul' => ["a\x00b.mp3"],
            'delete char' => ["a\x7fb.mp3"],
            'empty segment' => ['a//b.mp3'],
            'trailing slash' => ['a/b/'],
            'empty key' => [''],
        ];
    }

    #[DataProvider('hostileKeyProvider')]
    public function testIsValidKeyRejectsHostileKeys(string $key): void
    {
        self::assertFalse(MediaManifest::isValidKey($key));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptableKeyProvider(): array
    {
        return [
            'simple' => ['a.mp3'],
            'nested' => ['assets/audio/ep-12.mp3'],
            'spaces and unicode' => ['assets/épisode 1.mp3'],
            'dots inside names' => ['a..b/c.mp3'],
            'dotfile' => ['assets/.hidden.mp3'],
        ];
    }

    public function testIsValidKeyRejectsInvalidUtf8(): void
    {
        self::assertFalse(MediaManifest::isValidKey("assets/a\xffb.mp3"));
        self::assertFalse(MediaManifest::isValidKey("assets/\xc3\x28.mp3"));
    }

    #[DataProvider('acceptableKeyProvider')]
    public function testIsValidKeyAcceptsOrdinaryKeys(string $key): void
    {
        self::assertTrue(MediaManifest::isValidKey($key));
    }

    #[DataProvider('hostileKeyProvider')]
    public function testLoadRejectsHostileObjectKeys(string $key): void
    {
        $this->writeJson(['objects' => [$key => self::entryData()]]);

        $this->expectException(OffloadException::class);
        $this->load();
    }

    #[DataProvider('hostileKeyProvider')]
    public function testLoadRejectsHostileRetiredKeys(string $key): void
    {
        $this->writeJson(['retired' => [$key]]);

        $this->expectException(OffloadException::class);
        $this->load();
    }

    #[DataProvider('hostileKeyProvider')]
    public function testPutRetireAndPurgeRejectHostileKeys(string $key): void
    {
        $manifest = $this->load();

        foreach (
            [
                fn () => $manifest->put($key, $this->entry()),
                fn () => $manifest->retire($key),
                fn () => $manifest->purgeRetired($key),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('Expected OffloadException');
            } catch (OffloadException) {
                self::assertSame([], $manifest->objects());
            }
        }
    }

    public function testRetireMovesPathFromObjectsToRetired(): void
    {
        $manifest = $this->load();
        $manifest->put('a.mp3', $this->entry());
        $manifest->retire('a.mp3');

        self::assertFalse($manifest->has('a.mp3'));
        self::assertSame(['a.mp3'], $manifest->retired());
    }

    public function testRetireUnknownPathThrows(): void
    {
        $this->expectException(OffloadException::class);
        $this->load()->retire('nope.mp3');
    }

    public function testPutOfRetiredPathIsRefusedSoSetsStayDisjoint(): void
    {
        $manifest = $this->load();
        $manifest->put('a.mp3', $this->entry());
        $manifest->retire('a.mp3');

        try {
            $manifest->put('a.mp3', $this->entry());
            self::fail('Expected OffloadException');
        } catch (OffloadException) {
            self::assertFalse($manifest->has('a.mp3'));
            self::assertSame(['a.mp3'], $manifest->retired());
        }
    }

    public function testPurgeRetiredThenPutIsAllowed(): void
    {
        $manifest = $this->load();
        $manifest->put('a.mp3', $this->entry());
        $manifest->retire('a.mp3');
        $manifest->purgeRetired('a.mp3');
        $manifest->put('a.mp3', $this->entry());

        self::assertSame([], $manifest->retired());
        self::assertTrue($manifest->has('a.mp3'));
    }

    public function testPurgeRetiredOfUnknownPathIsANoOp(): void
    {
        $manifest = $this->load();
        $manifest->purgeRetired('never.mp3');

        self::assertSame([], $manifest->retired());
    }

    public function testPutReplacesExistingEntry(): void
    {
        $manifest = $this->load();
        $manifest->put('a.mp3', $this->entry(1));
        $manifest->put('a.mp3', $this->entry(2));

        self::assertSame(2, $manifest->get('a.mp3')?->size);
        self::assertCount(1, $manifest->objects());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidLocationProvider(): array
    {
        return [
            'bucket with markup' => [['bucket' => '<b>x</b>', 'endpoint' => null, 'prefix' => 'site']],
            'bucket uppercase' => [['bucket' => 'MyBucket', 'endpoint' => null, 'prefix' => 'site']],
            'bucket control char' => [['bucket' => "bkt\e[31m", 'endpoint' => null, 'prefix' => 'site']],
            'bucket too short' => [['bucket' => 'ab', 'endpoint' => null, 'prefix' => 'site']],
            'prefix traversal' => [['bucket' => 'bkt', 'endpoint' => null, 'prefix' => '../x']],
            'prefix leading slash' => [['bucket' => 'bkt', 'endpoint' => null, 'prefix' => '/x']],
            'prefix control char' => [['bucket' => 'bkt', 'endpoint' => null, 'prefix' => "a\nb"]],
            'endpoint http remote' => [['bucket' => 'bkt', 'endpoint' => 'http://s3.example.com', 'prefix' => 'site']],
            'endpoint credentials' => [['bucket' => 'bkt', 'endpoint' => 'https://u:p@s3.example.com', 'prefix' => '']],
            'endpoint control char' => [
                ['bucket' => 'bkt', 'endpoint' => "https://s3.example.com\e[2J", 'prefix' => ''],
            ],
            'endpoint not a url' => [['bucket' => 'bkt', 'endpoint' => 'javascript:alert(1)', 'prefix' => 'site']],
        ];
    }

    /**
     * @param array<string, mixed> $location
     */
    #[DataProvider('invalidLocationProvider')]
    public function testLoadRejectsAStoredLocationThatIsNotValidWithoutEchoingIt(array $location): void
    {
        $this->writeJson(['location' => $location]);

        try {
            $this->load();
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('location', $e->getMessage());
            $leaks = '/[\x00-\x1f]|<b>|javascript|s3\.example\.com/';
            self::assertDoesNotMatchRegularExpression($leaks, $e->getMessage());
        }
    }

    public function testLoadAcceptsALoopbackHttpEndpointAndAnEmptyPrefix(): void
    {
        $this->writeJson(['location' => ['bucket' => 'bkt', 'endpoint' => 'http://localhost:9000', 'prefix' => '']]);

        $manifest = $this->load(new ManifestLocation('bkt', 'http://localhost:9000', ''));

        self::assertSame([], $manifest->objects());
    }

    public function testSaveAfterReloadPreservesStoredLocationNotJustConfigured(): void
    {
        $this->writeJson();
        $manifest = $this->load();
        $manifest->put('a.mp3', $this->entry());
        $manifest->save();

        $data = json_decode((string) file_get_contents($this->file), true);

        self::assertIsArray($data);
        self::assertSame('bkt', $data['location']['bucket']);
        self::assertNull($data['location']['endpoint']);
        self::assertSame('site', $data['location']['prefix']);
    }
}
