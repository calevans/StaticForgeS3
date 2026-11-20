<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Filesystem;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Filesystem\AtomicFile;
use Calevans\StaticForgeS3\Tests\TestCase;

final class AtomicFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sf3-atomic-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        chmod($this->dir, 0755);
        foreach (scandir($this->dir) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $path = $this->dir . '/' . $item;
                is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
            }
        }
        rmdir($this->dir);
    }

    /**
     * @return list<string>
     */
    private function listing(): array
    {
        return array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
    }

    public function testWriteReplacesTheDestinationWithWorldReadableContentAndLeavesNoTemporaryFile(): void
    {
        file_put_contents($this->dir . '/target.json', 'old');

        AtomicFile::write($this->dir . '/target.json', 'new content', '.t-');

        self::assertSame('new content', file_get_contents($this->dir . '/target.json'));
        self::assertSame(0644, fileperms($this->dir . '/target.json') & 0777);
        self::assertSame(['target.json'], $this->listing());
    }

    public function testAFailedReplaceLeavesTheDestinationAloneAndNoTemporaryFile(): void
    {
        mkdir($this->dir . '/target');

        try {
            AtomicFile::write($this->dir . '/target', 'x', '.t-');
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('target', $e->getMessage());
        }

        self::assertSame(['target'], $this->listing());
    }

    public function testTempInCreatesTheFileInTheRequestedDirectory(): void
    {
        $temp = AtomicFile::tempIn($this->dir, '.t-');

        self::assertSame(realpath($this->dir), realpath(dirname($temp)));
        self::assertFileExists($temp);
    }

    public function testTempInFailsRatherThanFallingBackToTheSystemTempDirectory(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can write to a read-only directory');
        }
        chmod($this->dir, 0555);
        $before = glob(sys_get_temp_dir() . '/.t-*') ?: [];

        try {
            AtomicFile::tempIn($this->dir, '.t-');
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString($this->dir, $e->getMessage());
        }

        self::assertSame($before, glob(sys_get_temp_dir() . '/.t-*') ?: []);
    }

    public function testFlushAcceptsAnExistingFileAndRejectsAMissingOne(): void
    {
        file_put_contents($this->dir . '/f', 'x');
        AtomicFile::flush($this->dir . '/f');

        $this->expectException(OffloadException::class);

        @AtomicFile::flush($this->dir . '/missing');
    }

    public function testPublishWithoutOverwriteLinksIntoAFreeNameAndRemovesTheStagedFile(): void
    {
        file_put_contents($this->dir . '/staged', 'payload');

        self::assertTrue(AtomicFile::publish($this->dir . '/staged', $this->dir . '/final', false));

        self::assertSame('payload', file_get_contents($this->dir . '/final'));
        self::assertSame(['final'], $this->listing());
    }

    public function testPublishWithoutOverwriteNeverReplacesAnExistingFile(): void
    {
        file_put_contents($this->dir . '/staged', 'payload');
        file_put_contents($this->dir . '/final', 'mine');

        self::assertFalse(AtomicFile::publish($this->dir . '/staged', $this->dir . '/final', false));

        self::assertSame('mine', file_get_contents($this->dir . '/final'));
        self::assertSame(['final'], $this->listing());
    }

    public function testPublishWithoutOverwriteTreatsADanglingSymlinkAsTaken(): void
    {
        file_put_contents($this->dir . '/staged', 'payload');
        symlink($this->dir . '/nowhere', $this->dir . '/final');

        self::assertFalse(AtomicFile::publish($this->dir . '/staged', $this->dir . '/final', false));

        self::assertFileDoesNotExist($this->dir . '/nowhere');
        self::assertTrue(is_link($this->dir . '/final'));
    }

    public function testPublishWithoutOverwriteFallsBackToRenameWhenLinkingIsUnavailable(): void
    {
        // link() refuses directories exactly as a filesystem without hard links refuses files, while rename() works.
        mkdir($this->dir . '/staged');

        self::assertTrue(AtomicFile::publish($this->dir . '/staged', $this->dir . '/final', false));

        self::assertDirectoryExists($this->dir . '/final');
        self::assertSame(['final'], $this->listing());
    }

    public function testPublishWithOverwriteReplacesTheDestination(): void
    {
        file_put_contents($this->dir . '/staged', 'payload');
        file_put_contents($this->dir . '/final', 'mine');

        self::assertTrue(AtomicFile::publish($this->dir . '/staged', $this->dir . '/final', true));

        self::assertSame('payload', file_get_contents($this->dir . '/final'));
        self::assertSame(['final'], $this->listing());
    }

    public function testPublishThrowsWhenTheStagedFileCannotBeMoved(): void
    {
        $this->expectException(OffloadException::class);

        @AtomicFile::publish($this->dir . '/missing', $this->dir . '/final', false);
    }

    public function testLeftoversFindsOnlyStagedFilesAndHonoursRecursion(): void
    {
        mkdir($this->dir . '/sub');
        file_put_contents($this->dir . '/.s3-download-a', 'x');
        file_put_contents($this->dir . '/.s3-media-b', 'x');
        file_put_contents($this->dir . '/sub/.s3-download-c', 'x');
        file_put_contents($this->dir . '/keep.mp3', 'x');
        symlink($this->dir . '/keep.mp3', $this->dir . '/.s3-media-link');

        self::assertSame(
            [$this->dir . '/.s3-download-a', $this->dir . '/.s3-media-b', $this->dir . '/sub/.s3-download-c'],
            AtomicFile::leftovers($this->dir, true),
        );
        self::assertSame(
            [$this->dir . '/.s3-download-a', $this->dir . '/.s3-media-b'],
            AtomicFile::leftovers($this->dir, false),
        );
        self::assertSame([], AtomicFile::leftovers($this->dir . '/missing', true));

        unlink($this->dir . '/sub/.s3-download-c');
    }
}
