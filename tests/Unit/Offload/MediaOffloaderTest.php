<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Offload;

use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Offload\MediaOffloader;
use Calevans\StaticForgeS3\Offload\OffloadOptions;
use Calevans\StaticForgeS3\Offload\OffloadReport;
use Calevans\StaticForgeS3\Offload\SourceTree;
use Calevans\StaticForgeS3\Storage\ObjectStore;
use Calevans\StaticForgeS3\Tests\Support\HookedObjectStore;
use Calevans\StaticForgeS3\Tests\Support\InMemoryObjectStore;
use Calevans\StaticForgeS3\Tests\TestCase;
use EICC\Utils\Log;
use PHPUnit\Framework\MockObject\MockObject;

final class MediaOffloaderTest extends TestCase
{
    private string $root;
    private string $source;
    private string $build;
    private string $manifestFile;
    private InMemoryObjectStore $store;
    private ManifestLocation $location;
    private MockObject&Log $log;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sf3-offloader-' . bin2hex(random_bytes(6));
        $this->source = $this->root . '/content';
        $this->build = $this->root . '/public';
        mkdir($this->source, 0755, true);
        mkdir($this->build, 0755, true);
        $this->manifestFile = $this->root . '/' . MediaManifest::FILENAME;
        $this->store = new InMemoryObjectStore();
        $this->location = new ManifestLocation('bucket', null, 'site');
        $this->log = $this->createMock(Log::class);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $this->removeTree($path . '/' . $item);
            }
        }
        rmdir($path);
    }

    private function write(string $file, string $body): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $body);
    }

    /** Same bytes in the source tree and in the build output, the normal case for a copied asset. */
    private function media(string $path, string $body = 'audio-bytes'): void
    {
        $this->write($this->source . '/' . $path, $body);
        $this->write($this->build . '/' . $path, $body);
    }

    private function config(?string $acl = null): OffloadConfig
    {
        return new OffloadConfig(['mp3', 'mp4'], 'https://cdn.example.com', 'site', $acl);
    }

    private function manifest(): MediaManifest
    {
        return MediaManifest::load($this->manifestFile, $this->location);
    }

    private function offloader(?ObjectStore $store = null, ?OffloadConfig $config = null): MediaOffloader
    {
        $config ??= $this->config();

        return new MediaOffloader(
            $store ?? $this->store,
            $config,
            new SourceTree($this->source, $config),
            $this->log,
        );
    }

    /**
     * What the callers hand the offloader: the offloadable paths of the build.
     *
     * @return list<string>
     */
    private function paths(?OffloadConfig $config = null, ?string $buildRoot = null): array
    {
        return (new SourceTree($this->source, $config ?? $this->config()))->offloadableIn($buildRoot ?? $this->build);
    }

    /**
     * @param array<string, int> $tagged
     * @param array<string, string> $durations
     */
    private function runOffload(
        ?MediaManifest $manifest = null,
        array $tagged = [],
        array $durations = [],
        ?OffloadOptions $options = null,
        ?ObjectStore $store = null,
    ): OffloadReport {
        return $this->offloader($store)->offload(
            $this->build,
            $this->paths(),
            $manifest ?? $this->manifest(),
            $tagged,
            $durations,
            $options ?? new OffloadOptions(),
        );
    }

    private function sha(string $body): string
    {
        return hash('sha256', $body);
    }

    private function entryFor(string $body, ?string $restoredBody = null): ManifestEntry
    {
        return new ManifestEntry(
            strlen($restoredBody ?? $body),
            $this->sha($restoredBody ?? $body),
            $this->sha($body),
            'audio/mpeg',
        );
    }

    // Happy path

    public function testOffloadUploadsVerifiesAndDeletesTheSource(): void
    {
        $this->media('assets/a.mp3', 'AAA');

        $report = $this->runOffload();

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame(['assets/a.mp3'], $report->deleted);
        self::assertSame([], $report->unchanged);
        self::assertSame([], $report->kept);
        self::assertSame('AAA', $this->store->body('site/assets/a.mp3'));
        self::assertFileDoesNotExist($this->source . '/assets/a.mp3');
        self::assertFileExists($this->build . '/assets/a.mp3');
    }

    public function testOffloadRecordsTheEntryInTheSavedManifest(): void
    {
        $this->media('assets/a.mp3', 'AAA');

        $this->runOffload(durations: ['assets/a.mp3' => '12:34']);

        $entry = $this->manifest()->get('assets/a.mp3');
        self::assertNotNull($entry);
        self::assertSame(3, $entry->size);
        self::assertSame($this->sha('AAA'), $entry->sha256);
        self::assertSame($this->sha('AAA'), $entry->sourceSha256);
        self::assertSame('12:34', $entry->duration);
    }

    public function testOffloadProcessesFilesInSortedOrder(): void
    {
        $this->media('assets/b.mp3', 'B');
        $this->media('assets/a.mp3', 'A');
        $this->media('z/c.mp4', 'C');

        $report = $this->runOffload();

        self::assertSame(['assets/a.mp3', 'assets/b.mp3', 'z/c.mp4'], $report->uploaded);
        self::assertSame(
            ['put:site/assets/a.mp3', 'headSize:site/assets/a.mp3', 'put:site/assets/b.mp3'],
            array_slice($this->store->calls(), 0, 3)
        );
    }

    public function testOffloadSendsTheDetectedContentTypeAndTheConfiguredAcl(): void
    {
        $this->media('assets/a.mp3', "ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat("\x00", 64));
        $expected = mime_content_type($this->build . '/assets/a.mp3');

        $report = $this->offloader(null, $this->config('public-read'))->offload(
            $this->build,
            $this->paths(),
            $this->manifest(),
            [],
            [],
            new OffloadOptions(),
        );

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame($expected, $this->store->contentType('site/assets/a.mp3'));
        self::assertSame($expected, $this->manifest()->get('assets/a.mp3')?->type);
        self::assertSame('public-read', $this->store->acl('site/assets/a.mp3'));
    }

    public function testOffloadUploadsMarkupDisguisedAsMediaAsAnOctetStream(): void
    {
        $this->media('assets/a.mp3', '<html><script>alert(1)</script></html>');

        $report = $this->runOffload();

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame('application/octet-stream', $this->store->contentType('site/assets/a.mp3'));
        self::assertSame('application/octet-stream', $this->manifest()->get('assets/a.mp3')?->type);
    }

    public function testOffloadSendsNoAclWhenNoneIsConfigured(): void
    {
        $this->media('assets/a.mp3');

        $this->runOffload();

        self::assertNull($this->store->acl('site/assets/a.mp3'));
    }

    public function testOffloadFallsBackToOctetStreamForAnEmptyUntaggedFile(): void
    {
        $this->media('assets/a.mp3', '');

        $this->runOffload();

        self::assertNotNull($this->store->contentType('site/assets/a.mp3'));
        self::assertSame(0, $this->manifest()->get('assets/a.mp3')?->size);
    }

    // Ordering: manifest before delete

    public function testManifestIsSavedAndSourceStillPresentWhenTheDeleteVerificationStarts(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $hooked = new HookedObjectStore($this->store);
        $seen = [];
        $hooked->beforeHead = function (string $key) use (&$seen): void {
            $seen[] = [
                'manifest' => $this->manifest()->has('assets/a.mp3'),
                'source' => is_file($this->source . '/assets/a.mp3'),
            ];
        };

        $this->runOffload(store: $hooked);

        self::assertSame([['manifest' => true, 'source' => true]], $seen);
        self::assertFileDoesNotExist($this->source . '/assets/a.mp3');
    }

    public function testManifestIsSavedAfterEveryUploadBeforeTheNextFileIsTouched(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $this->media('assets/b.mp3', 'BBB');
        $hooked = new HookedObjectStore($this->store);
        $manifestAtSecondPut = null;
        $hooked->beforePut = function (string $key) use (&$manifestAtSecondPut): void {
            if ($key === 'site/assets/b.mp3') {
                $manifestAtSecondPut = $this->manifest()->has('assets/a.mp3');
            }
        };

        $this->runOffload(store: $hooked);

        self::assertTrue($manifestAtSecondPut);
    }

    // Integrity

    public function testUntaggedOutputWithDifferentContentThrowsBeforeAnyUpload(): void
    {
        $this->write($this->source . '/assets/a.mp3', 'SOURCE');
        $this->write($this->build . '/assets/a.mp3', 'OUTPUT');

        try {
            $this->runOffload();
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('Build output for assets/a.mp3 differs', $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/a.mp3');
        self::assertFileDoesNotExist($this->manifestFile);
    }

    public function testUntaggedOutputWithDifferentSizeThrows(): void
    {
        $this->write($this->source . '/assets/a.mp3', 'SOURCE');
        $this->write($this->build . '/assets/a.mp3', 'SRC');

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('partial or stale');

        $this->runOffload();
    }

    public function testTaggedOutputMayDifferFromTheSourceAndIsUploadedAsBuilt(): void
    {
        $this->write($this->source . '/assets/a.mp3', 'SOURCE');
        $this->write($this->build . '/assets/a.mp3', 'TAGGED-OUTPUT');

        $report = $this->runOffload(
            tagged: ['assets/a.mp3' => strlen('TAGGED-OUTPUT')],
            durations: ['assets/a.mp3' => '01:02'],
        );

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame('TAGGED-OUTPUT', $this->store->body('site/assets/a.mp3'));
        $entry = $this->manifest()->get('assets/a.mp3');
        self::assertNotNull($entry);
        self::assertSame(strlen('TAGGED-OUTPUT'), $entry->size);
        self::assertSame($this->sha('TAGGED-OUTPUT'), $entry->sha256);
        self::assertSame($this->sha('SOURCE'), $entry->sourceSha256);
        self::assertSame('01:02', $entry->duration);
        self::assertFileDoesNotExist($this->source . '/assets/a.mp3');
    }

    public function testTaggedOutputThatIsEmptyThrows(): void
    {
        $this->write($this->source . '/assets/a.mp3', 'SOURCE');
        $this->write($this->build . '/assets/a.mp3', '');

        try {
            $this->runOffload(tagged: ['assets/a.mp3' => 0]);
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('podcast package recorded', $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/a.mp3');
    }

    public function testTaggedOutputWhoseSizeIsNotTheRecordedMediaLengthThrowsBeforeAnyUpload(): void
    {
        $this->write($this->source . '/assets/a.mp3', 'SOURCE');
        // Non-empty and different from the source, which the old exemption accepted: a stale or swapped copy.
        $this->write($this->build . '/assets/a.mp3', 'SOMETHING-ELSE-ENTIRELY');

        try {
            $this->runOffload(tagged: ['assets/a.mp3' => strlen('TAGGED-OUTPUT')]);
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('assets/a.mp3', $e->getMessage());
            self::assertStringContainsString((string) strlen('TAGGED-OUTPUT'), $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/a.mp3');
        self::assertFileDoesNotExist($this->manifestFile);
    }

    public function testTaggedOutputMissingFromTheBuildThrows(): void
    {
        $this->write($this->source . '/assets/a.mp3', 'SOURCE');
        $this->write($this->build . '/assets/other.txt', 'x');

        $this->expectException(OffloadException::class);

        $this->offloader()->offload(
            $this->build,
            ['assets/a.mp3'],
            $this->manifest(),
            ['assets/a.mp3' => 6],
            [],
            new OffloadOptions(),
        );
    }

    public function testTaggingOnePathDoesNotExemptAnother(): void
    {
        $this->write($this->source . '/assets/a.mp3', 'SOURCE-A');
        $this->write($this->build . '/assets/a.mp3', 'OUTPUT-A');
        $this->media('assets/b.mp3', 'BBB');

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('assets/a.mp3');

        $this->runOffload(tagged: ['assets/b.mp3' => 3]);
    }

    // Change detection

    public function testChangedSourceWithoutReplaceThrowsAndLeavesTheS3CopyAlone(): void
    {
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('OLD'));
        $manifest->save();
        $this->store->seed('site/assets/a.mp3', 'OLD');
        $this->media('assets/a.mp3', 'NEW-CONTENT');

        try {
            $this->runOffload();
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('media:upload --replace assets/a.mp3', $e->getMessage());
        }

        self::assertSame('OLD', $this->store->body('site/assets/a.mp3'));
        self::assertNotContains('put:site/assets/a.mp3', $this->store->calls());
        self::assertFileExists($this->source . '/assets/a.mp3');
    }

    public function testChangedSourceWithReplaceUploadsAndUpdatesTheEntry(): void
    {
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('OLD'));
        $manifest->save();
        $this->store->seed('site/assets/a.mp3', 'OLD');
        $this->media('assets/a.mp3', 'NEW-CONTENT');

        $report = $this->runOffload(options: new OffloadOptions(replace: ['assets/a.mp3']));

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame('NEW-CONTENT', $this->store->body('site/assets/a.mp3'));
        self::assertSame($this->sha('NEW-CONTENT'), $this->manifest()->get('assets/a.mp3')?->sha256);
        self::assertFileDoesNotExist($this->source . '/assets/a.mp3');
    }

    public function testReplaceUploadsAgainEvenWhenTheSourceHashMatchesTheEntry(): void
    {
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('AAA'));
        $manifest->save();
        $this->media('assets/a.mp3', 'AAA');

        $report = $this->runOffload(options: new OffloadOptions(replace: ['assets/a.mp3']));

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame([], $report->unchanged);
        self::assertSame('AAA', $this->store->body('site/assets/a.mp3'));
    }

    public function testReplaceRetagsAnEvictedEpisodeRestoredByMediaDownload(): void
    {
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('ORIGINAL', 'TAGGED'));
        $manifest->save();
        $this->store->seed('site/assets/a.mp3', 'TAGGED');
        $this->write($this->source . '/assets/a.mp3', 'TAGGED');
        $this->write($this->build . '/assets/a.mp3', 'RETAGGED');

        $report = $this->runOffload(
            tagged: ['assets/a.mp3' => strlen('RETAGGED')],
            options: new OffloadOptions(replace: ['assets/a.mp3']),
        );

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame('RETAGGED', $this->store->body('site/assets/a.mp3'));
        self::assertSame($this->sha('RETAGGED'), $this->manifest()->get('assets/a.mp3')?->sha256);
    }

    public function testReplaceOfOneFileDoesNotAllowAnotherChangedFileThrough(): void
    {
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('OLD-A'));
        $manifest->put('assets/b.mp3', $this->entryFor('OLD-B'));
        $manifest->save();
        $this->store->seed('site/assets/a.mp3', 'OLD-A');
        $this->store->seed('site/assets/b.mp3', 'OLD-B');
        $this->media('assets/a.mp3', 'NEW-A');
        $this->media('assets/b.mp3', 'NEW-B');

        try {
            $this->runOffload(options: new OffloadOptions(replace: ['assets/a.mp3']));
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('assets/b.mp3', $e->getMessage());
        }

        self::assertSame('NEW-A', $this->store->body('site/assets/a.mp3'));
        self::assertSame('OLD-B', $this->store->body('site/assets/b.mp3'));
    }

    public function testUnchangedSourceIsNotUploadedAgainButIsDeleted(): void
    {
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('AAA'));
        $manifest->save();
        $this->store->seed('site/assets/a.mp3', 'AAA');
        $this->media('assets/a.mp3', 'AAA');

        $report = $this->runOffload();

        self::assertSame(['assets/a.mp3'], $report->unchanged);
        self::assertSame([], $report->uploaded);
        self::assertSame(['assets/a.mp3'], $report->deleted);
        self::assertNotContains('put:site/assets/a.mp3', $this->store->calls());
        self::assertFileDoesNotExist($this->source . '/assets/a.mp3');
    }

    public function testFileRestoredWithTheUploadedBytesCountsAsUnchanged(): void
    {
        // Uploaded copy was tagged (differs from the original source); media:download restored those bytes.
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('ORIGINAL', 'TAGGED-COPY'));
        $manifest->save();
        $this->store->seed('site/assets/a.mp3', 'TAGGED-COPY');
        $this->write($this->source . '/assets/a.mp3', 'TAGGED-COPY');
        $this->write($this->build . '/assets/a.mp3', 'TAGGED-COPY');

        $report = $this->runOffload();

        self::assertSame(['assets/a.mp3'], $report->unchanged);
        self::assertSame([], $report->uploaded);
        self::assertNotContains('put:site/assets/a.mp3', $this->store->calls());
        self::assertFileDoesNotExist($this->source . '/assets/a.mp3');
    }

    // Delete safety

    public function testSourceChangedAfterTheSnapshotIsKeptWithAWarning(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $hooked = new HookedObjectStore($this->store);
        $hooked->beforeHead = function (): void {
            file_put_contents($this->source . '/assets/a.mp3', 'AAA-EDITED-MEANWHILE');
        };
        $this->log->expects(self::once())
            ->method('log')
            ->with('WARNING', self::stringContains('kept assets/a.mp3: source changed during the run'));

        $report = $this->runOffload(store: $hooked);

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame([], $report->deleted);
        self::assertSame(['assets/a.mp3' => 'source changed during the run'], $report->kept);
        self::assertSame('AAA-EDITED-MEANWHILE', file_get_contents($this->source . '/assets/a.mp3'));
    }

    public function testSourceReplacedByADifferentFileOfTheSameSizeAndMtimeIsKept(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $file = $this->source . '/assets/a.mp3';
        $mtime = (int) filemtime($file);
        $hooked = new HookedObjectStore($this->store);
        $hooked->beforeHead = function () use ($file, $mtime): void {
            // Size and mtime forged back, and the whole second-resolution ctime may match: only the inode can tell.
            // The replacement exists before the original goes, so it cannot reuse the original's inode.
            file_put_contents($file . '.new', 'BBB');
            touch($file . '.new', $mtime);
            rename($file . '.new', $file);
        };

        $report = $this->runOffload(store: $hooked);

        self::assertSame([], $report->deleted);
        self::assertSame(['assets/a.mp3' => 'source changed during the run'], $report->kept);
        self::assertSame('BBB', file_get_contents($file));
    }

    public function testSourceWhoseDirectoryBecomesASymlinkBeforeTheDeleteIsKept(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $outside = $this->root . '/outside';
        mkdir($outside);
        // A hard link keeps inode and ctime identical, so only the realpath check can notice the swap.
        link($this->source . '/assets/a.mp3', $outside . '/a.mp3');
        $hooked = new HookedObjectStore($this->store);
        $hooked->beforeHead = function () use ($outside): void {
            rename($this->source . '/assets', $this->source . '/assets.real');
            symlink($outside, $this->source . '/assets');
        };

        $report = $this->runOffload(store: $hooked);

        self::assertSame([], $report->deleted);
        self::assertSame(['assets/a.mp3' => 'path resolves outside the source directory'], $report->kept);
        self::assertFileExists($outside . '/a.mp3');
        self::assertFileExists($this->source . '/assets.real/a.mp3');
    }

    public function testSourceRemovedAfterTheSnapshotIsReportedAsKept(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $hooked = new HookedObjectStore($this->store);
        $hooked->beforeHead = function (): void {
            unlink($this->source . '/assets/a.mp3');
        };
        $this->log->expects(self::once())->method('log')->with('WARNING', self::anything());

        $report = $this->runOffload(store: $hooked);

        self::assertSame([], $report->deleted);
        self::assertArrayHasKey('assets/a.mp3', $report->kept);
    }

    public function testHeadSizeMismatchThrowsAndKeepsTheSource(): void
    {
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('AAA'));
        $manifest->save();
        $this->store->seed('site/assets/a.mp3', 'TRUNCATED-OR-DIFFERENT');
        $this->media('assets/a.mp3', 'AAA');

        try {
            $this->runOffload();
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('local copy kept', $e->getMessage());
            self::assertStringContainsString('assets/a.mp3', $e->getMessage());
        }

        self::assertFileExists($this->source . '/assets/a.mp3');
    }

    public function testMissingRemoteObjectThrowsAndKeepsTheSource(): void
    {
        $manifest = $this->manifest();
        $manifest->put('assets/a.mp3', $this->entryFor('AAA'));
        $manifest->save();
        $this->media('assets/a.mp3', 'AAA');

        try {
            $this->runOffload();
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('no object', $e->getMessage());
        }

        self::assertFileExists($this->source . '/assets/a.mp3');
    }

    public function testHeadFailureThrowsAfterTheUploadIsSavedAndKeepsTheSource(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $this->store->failOn('headSize', 'AccessDenied');

        try {
            $this->runOffload();
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('AccessDenied', $e->getMessage());
        }

        self::assertTrue($this->manifest()->has('assets/a.mp3'));
        self::assertFileExists($this->source . '/assets/a.mp3');
    }

    public function testUploadFailureThrowsAndKeepsEarlierEntriesSaved(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $this->media('assets/b.mp3', 'BBB');
        $hooked = new HookedObjectStore($this->store);
        $hooked->beforePut = static function (string $key): void {
            if ($key === 'site/assets/b.mp3') {
                throw new OffloadException('upload of b failed');
            }
        };

        try {
            $this->runOffload(store: $hooked);
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('upload of b failed', $e->getMessage());
        }

        $saved = $this->manifest();
        self::assertTrue($saved->has('assets/a.mp3'));
        self::assertFalse($saved->has('assets/b.mp3'));
        self::assertFileDoesNotExist($this->source . '/assets/a.mp3');
        self::assertFileExists($this->source . '/assets/b.mp3');
    }

    // Resume

    public function testRunResumesAfterAnUploadFailureWithoutRepeatingFinishedWork(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $this->media('assets/b.mp3', 'BBB');
        $hooked = new HookedObjectStore($this->store);
        $flaky = new \stdClass();
        $flaky->fail = true;
        $hooked->beforePut = static function (string $key) use ($flaky): void {
            if ($flaky->fail && $key === 'site/assets/b.mp3') {
                throw new OffloadException('flaky');
            }
        };

        try {
            $this->runOffload(store: $hooked);
            self::fail('Expected an OffloadException');
        } catch (OffloadException) {
        }
        $flaky->fail = false;
        $callsBefore = count($this->store->calls());

        $report = $this->runOffload(store: $hooked);

        // a's source was deleted on the first run, so it is no longer offloadable; only b remains.
        self::assertSame(['assets/b.mp3'], $report->uploaded);
        self::assertSame(['assets/b.mp3'], $report->deleted);
        self::assertSame(
            ['put:site/assets/b.mp3', 'headSize:site/assets/b.mp3'],
            array_slice($this->store->calls(), $callsBefore),
        );
        self::assertTrue($this->manifest()->has('assets/a.mp3'));
        self::assertTrue($this->manifest()->has('assets/b.mp3'));
    }

    public function testRunResumesAfterAHeadFailureTreatingTheSavedUploadAsUnchanged(): void
    {
        $this->media('assets/a.mp3', 'AAA');
        $hooked = new HookedObjectStore($this->store);
        $flaky = new \stdClass();
        $flaky->fail = true;
        $hooked->beforeHead = static function () use ($flaky): void {
            if ($flaky->fail) {
                throw new OffloadException('HEAD timed out');
            }
        };

        try {
            $this->runOffload(store: $hooked);
            self::fail('Expected an OffloadException');
        } catch (OffloadException) {
        }
        $flaky->fail = false;

        $report = $this->runOffload(store: $hooked);

        self::assertSame(['assets/a.mp3'], $report->unchanged);
        self::assertSame([], $report->uploaded);
        self::assertSame(['assets/a.mp3'], $report->deleted);
        self::assertSame(1, count(array_keys($this->store->calls(), 'put:site/assets/a.mp3', true)));
    }

    // Options

    public function testKeepLeavesSourcesInPlaceAndReportsThem(): void
    {
        $this->media('assets/a.mp3', 'AAA');

        $report = $this->runOffload(options: new OffloadOptions(keep: true));

        self::assertSame(['assets/a.mp3'], $report->uploaded);
        self::assertSame([], $report->deleted);
        self::assertSame(['assets/a.mp3' => 'kept by --keep'], $report->kept);
        self::assertFileExists($this->source . '/assets/a.mp3');
        self::assertTrue($this->manifest()->has('assets/a.mp3'));
    }

    // What is offloadable

    public function testDerivativeWithoutASourceFileIsIgnored(): void
    {
        $this->write($this->build . '/assets/derived.mp3', 'generated');
        $this->write($this->build . '/theme/intro.mp4', 'theme');

        $report = $this->runOffload();

        self::assertSame([], $report->uploaded);
        self::assertSame([], $report->deleted);
        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->build . '/assets/derived.mp3');
    }

    public function testFilesWithUndesignatedExtensionsAreIgnored(): void
    {
        $this->media('assets/notes.txt', 'text');
        $this->media('assets/cover.jpg', 'jpeg');

        $report = $this->runOffload();

        self::assertSame([], $report->uploaded);
        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/notes.txt');
    }

    public function testSymlinkedSourceIsNeverOffloadedOrDeleted(): void
    {
        $outside = $this->root . '/outside.mp3';
        $this->write($outside, 'SECRET');
        mkdir($this->source . '/assets', 0755, true);
        symlink($outside, $this->source . '/assets/link.mp3');
        $this->write($this->build . '/assets/link.mp3', 'SECRET');

        $report = $this->runOffload();

        self::assertSame([], $report->uploaded);
        self::assertSame([], $this->store->calls());
        self::assertFileExists($outside);
        self::assertTrue(is_link($this->source . '/assets/link.mp3'));
    }

    public function testSymlinkedBuildOutputIsNeverOffloaded(): void
    {
        $this->write($this->source . '/assets/a.mp3', 'AAA');
        mkdir($this->build . '/assets', 0755, true);
        symlink($this->source . '/assets/a.mp3', $this->build . '/assets/a.mp3');

        $report = $this->runOffload();

        self::assertSame([], $report->uploaded);
        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/a.mp3');
    }

    public function testFilesBehindASymlinkedSourceDirectoryAreNeverOffloadedEvenWithARealBuildDirectory(): void
    {
        $outside = $this->root . '/outside';
        $this->write($outside . '/x.mp3', 'XXX');
        symlink($outside, $this->source . '/linked');
        $this->write($this->build . '/linked/x.mp3', 'XXX');

        $report = $this->runOffload();

        self::assertSame([], $this->paths());
        self::assertSame([], $report->uploaded);
        self::assertSame([], $this->store->calls());
        self::assertFileExists($outside . '/x.mp3');
    }

    public function testFilesBehindASymlinkedDirectoryAreNeverOffloaded(): void
    {
        $outside = $this->root . '/outside';
        $this->write($outside . '/x.mp3', 'XXX');
        symlink($outside, $this->source . '/linked');
        symlink($outside, $this->build . '/linked');

        $report = $this->runOffload();

        self::assertSame([], $report->uploaded);
        self::assertSame([], $this->store->calls());
        self::assertFileExists($outside . '/x.mp3');
    }

    public function testOffloadWithNothingToDoReturnsAnEmptyReportAndTouchesNothing(): void
    {
        $report = $this->runOffload();

        self::assertSame([], $report->uploaded);
        self::assertSame([], $report->unchanged);
        self::assertSame([], $report->deleted);
        self::assertSame([], $report->kept);
        self::assertSame([], $this->store->calls());
        self::assertFileDoesNotExist($this->manifestFile);
    }

    public function testBuildRootWithATrailingSlashIsAccepted(): void
    {
        $this->media('assets/a.mp3', 'AAA');

        $report = $this->offloader()->offload(
            $this->build . '/',
            $this->paths(null, $this->build . '/'),
            $this->manifest(),
            [],
            [],
            new OffloadOptions(),
        );

        self::assertSame(['assets/a.mp3'], $report->uploaded);
    }
}
