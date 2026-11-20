<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Manifest;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\ManifestLock;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Tests\TestCase;

final class ManifestLockTest extends TestCase
{
    private string $dir;
    private string $manifest;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sf3-lock-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
        $this->manifest = $this->dir . '/' . MediaManifest::FILENAME;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testRunReturnsTheCallbackResultAndUsesTheLockFileNextToTheManifest(): void
    {
        $result = ManifestLock::run($this->manifest, fn (): string => 'done');

        self::assertSame('done', $result);
        self::assertSame('s3-media.json.lock', basename($this->manifest . ManifestLock::SUFFIX));
        self::assertFileExists($this->manifest . '.lock');
    }

    public function testASecondRunWhileTheFirstIsInsideItsCallbackFailsImmediately(): void
    {
        $inner = null;

        ManifestLock::run($this->manifest, function () use (&$inner): void {
            try {
                ManifestLock::run($this->manifest, static fn (): null => null);
            } catch (OffloadException $e) {
                $inner = $e->getMessage();
            }
        });

        self::assertSame('Another media operation is running; wait for it to finish', $inner);
    }

    public function testTheLockIsReleasedWhenTheCallbackReturns(): void
    {
        ManifestLock::run($this->manifest, static fn (): null => null);

        self::assertSame('again', ManifestLock::run($this->manifest, static fn (): string => 'again'));
    }

    public function testTheExceptionPropagatesWhenTheCallbackThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');

        ManifestLock::run($this->manifest, static function (): void {
            throw new \RuntimeException('boom');
        });
    }

    public function testAnUnopenableLockFileIsReportedAsAnOffloadException(): void
    {
        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('Cannot open the lock file');

        ManifestLock::run($this->dir . '/missing-dir/' . MediaManifest::FILENAME, static fn (): null => null);
    }

    public function testALockPathThatIsASymlinkIsRefusedAndItsTargetIsNotCreated(): void
    {
        symlink($this->dir . '/target', $this->manifest . '.lock');
        $called = false;

        try {
            ManifestLock::run($this->manifest, function () use (&$called): void {
                $called = true;
            });
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('symbolic link', $e->getMessage());
        }

        self::assertFalse($called);
        self::assertFileDoesNotExist($this->dir . '/target');
    }

    public function testALockPathThatIsNotARegularFileIsRefusedWithoutBlocking(): void
    {
        if (!function_exists('posix_mkfifo') || !posix_mkfifo($this->manifest . '.lock', 0600)) {
            self::markTestSkipped('cannot create a FIFO here');
        }

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('not a regular file');

        ManifestLock::run($this->manifest, static fn (): null => null);
    }
}
