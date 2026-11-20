<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Commands;

use Calevans\StaticForgeS3\Commands\DownloadCommand;
use Calevans\StaticForgeS3\Tests\Support\HookedObjectStore;
use Calevans\StaticForgeS3\Tests\Support\SiteFixture;
use Calevans\StaticForgeS3\Tests\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class DownloadCommandTest extends TestCase
{
    private SiteFixture $site;

    protected function setUp(): void
    {
        $this->site = new SiteFixture();
        $this->site->manifest([
            'assets/audio/a.mp3' => 'aaaa',
            'assets/audio/b.mp3' => 'bbbb',
            'assets/audio2/c.mp3' => 'cccc',
            'top.mp3' => 'tttt',
        ]);
        $this->site->store->seed('site/assets/audio/a.mp3', 'aaaa');
        $this->site->store->seed('site/assets/audio/b.mp3', 'bbbb');
        $this->site->store->seed('site/assets/audio2/c.mp3', 'cccc');
        $this->site->store->seed('site/top.mp3', 'tttt');
    }

    protected function tearDown(): void
    {
        $this->site->cleanup();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function exec(array $input): CommandTester
    {
        $tester = new CommandTester(new DownloadCommand($this->site->setup));
        $tester->execute($input);

        return $tester;
    }

    public function testNoArgumentsRestoresEverythingAndLeavesNoTempFiles(): void
    {
        $tester = $this->exec([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('aaaa', file_get_contents($this->site->source . '/assets/audio/a.mp3'));
        self::assertSame('tttt', file_get_contents($this->site->source . '/top.mp3'));
        $restored = array_diff(scandir($this->site->source . '/assets/audio') ?: [], ['.', '..']);
        self::assertSame(['a.mp3', 'b.mp3'], array_values($restored));
        self::assertSame(0755, fileperms($this->site->source . '/assets/audio') & 0777);
        self::assertStringContainsString('4 downloaded, 0 skipped, 0 failed', $tester->getDisplay());
    }

    public function testDirectoryPrefixMatchesWholeSegmentsOnly(): void
    {
        $tester = $this->exec(['path' => ['/assets/audio/']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertFileExists($this->site->source . '/assets/audio/a.mp3');
        self::assertFileExists($this->site->source . '/assets/audio/b.mp3');
        self::assertFileDoesNotExist($this->site->source . '/assets/audio2/c.mp3');
        self::assertFileDoesNotExist($this->site->source . '/top.mp3');
    }

    public function testExactPathRestoresOneFile(): void
    {
        $this->exec(['path' => ['top.mp3']]);

        self::assertFileExists($this->site->source . '/top.mp3');
        self::assertFileDoesNotExist($this->site->source . '/assets/audio/a.mp3');
    }

    public function testExistingFileIsNeverOverwrittenWithoutForce(): void
    {
        $this->site->write($this->site->source . '/top.mp3', 'LOCAL EDIT');

        $tester = $this->exec(['path' => ['top.mp3']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('LOCAL EDIT', file_get_contents($this->site->source . '/top.mp3'));
        self::assertStringContainsString('skipped top.mp3', $tester->getDisplay());
        self::assertSame([], $this->site->store->calls());
    }

    public function testForceOverwrites(): void
    {
        $this->site->write($this->site->source . '/top.mp3', 'LOCAL EDIT');

        $tester = $this->exec(['path' => ['top.mp3'], '--force' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('tttt', file_get_contents($this->site->source . '/top.mp3'));
    }

    public function testForceFailsWhileAnotherMediaOperationHoldsTheLock(): void
    {
        $this->site->write($this->site->source . '/top.mp3', 'LOCAL EDIT');
        $lock = $this->site->holdLock();

        try {
            $tester = $this->exec(['path' => ['top.mp3'], '--force' => true]);
        } finally {
            fclose($lock);
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Another media operation is running', $tester->getDisplay());
        self::assertSame('LOCAL EDIT', file_get_contents($this->site->source . '/top.mp3'));
        self::assertSame([], $this->site->store->calls());
    }

    public function testForceReleasesTheLockWhenItIsDone(): void
    {
        self::assertSame(Command::SUCCESS, $this->exec(['path' => ['top.mp3'], '--force' => true])->getStatusCode());

        fclose($this->site->holdLock());
    }

    public function testWithoutForceTheLockIsNotNeeded(): void
    {
        $lock = $this->site->holdLock();

        try {
            $tester = $this->exec(['path' => ['top.mp3']]);
        } finally {
            fclose($lock);
        }

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execHooked(HookedObjectStore $store, array $input): CommandTester
    {
        $tester = new CommandTester(new DownloadCommand($this->site->setupWith($store)));
        $tester->execute($input);

        return $tester;
    }

    public function testAFileThatAppearsDuringTheDownloadIsNeverOverwrittenWithoutForce(): void
    {
        $hooked = new HookedObjectStore($this->site->store);
        $hooked->beforeDownload = function (): void {
            file_put_contents($this->site->source . '/top.mp3', 'APPEARED LATE');
        };

        $tester = $this->execHooked($hooked, ['path' => ['top.mp3']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('APPEARED LATE', file_get_contents($this->site->source . '/top.mp3'));
        self::assertStringContainsString('skipped top.mp3 (appeared locally', $tester->getDisplay());
        self::assertStringContainsString('0 downloaded, 1 skipped, 0 failed', $tester->getDisplay());
        self::assertSame(['.', '..', 'top.mp3'], scandir($this->site->source));
    }

    public function testAFileThatAppearsDuringTheDownloadIsReplacedWithForce(): void
    {
        $hooked = new HookedObjectStore($this->site->store);
        $hooked->beforeDownload = function (): void {
            file_put_contents($this->site->source . '/top.mp3', 'APPEARED LATE');
        };

        $tester = $this->execHooked($hooked, ['path' => ['top.mp3'], '--force' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('tttt', file_get_contents($this->site->source . '/top.mp3'));
        self::assertSame(['.', '..', 'top.mp3'], scandir($this->site->source));
    }

    public function testASymlinkThatAppearsDuringTheDownloadIsNotFollowedOrReplacedWithoutForce(): void
    {
        $target = $this->site->root . '/precious.txt';
        file_put_contents($target, 'PRECIOUS');
        $hooked = new HookedObjectStore($this->site->store);
        $hooked->beforeDownload = function () use ($target): void {
            symlink($target, $this->site->source . '/top.mp3');
        };

        $tester = $this->execHooked($hooked, ['path' => ['top.mp3']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('PRECIOUS', file_get_contents($target));
        self::assertTrue(is_link($this->site->source . '/top.mp3'));
    }

    public function testDownloadedFilesAreWorldReadableAndLeaveNoStagingFile(): void
    {
        $this->exec(['path' => ['top.mp3']]);

        self::assertSame(0644, fileperms($this->site->source . '/top.mp3') & 0777);
        self::assertSame(['.', '..', 'top.mp3'], scandir($this->site->source));
    }

    public function testErrorMessagesAreEscapedOnceNotTwice(): void
    {
        $tester = $this->exec(['path' => ['<b>x']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Nothing in the manifest matches <b>x', $tester->getDisplay());
        self::assertStringNotContainsString('\\', $tester->getDisplay());
    }

    public function testManifestIsNotModified(): void
    {
        $before = $this->site->manifestJson();

        $this->exec([]);

        self::assertSame($before, $this->site->manifestJson());
    }

    public function testFailedDownloadLeavesNothingBehindAndFails(): void
    {
        $this->site->store->failOn('download', 'boom');

        $tester = $this->exec(['path' => ['top.mp3']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(['.', '..'], scandir($this->site->source));
    }

    public function testContentThatDoesNotMatchTheManifestIsDiscarded(): void
    {
        $this->site->store->seed('site/top.mp3', 'tampered');

        $tester = $this->exec(['path' => ['top.mp3']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(['.', '..'], scandir($this->site->source));
    }

    public function testNoMatchFails(): void
    {
        $tester = $this->exec(['path' => ['nothing/here.mp3']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $this->site->store->calls());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostilePaths(): array
    {
        return [
            'dotdot' => ['../outside.mp3'],
            'nested dotdot' => ['assets/../../outside.mp3'],
            'backslash' => ['..\\outside.mp3'],
            'control character' => ["a\x00b.mp3"],
            'empty segment' => ['assets//a.mp3'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostilePaths')]
    public function testHostilePathArgumentIsRejectedBeforeAnyWrite(string $path): void
    {
        $tester = $this->exec(['path' => [$path]]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $this->site->store->calls());
        self::assertFileDoesNotExist($this->site->root . '/outside.mp3');
    }

    public function testHostileManifestKeyIsRefusedAndNothingIsWrittenOutside(): void
    {
        $hash = hash('sha256', 'evil');
        $this->site->rawManifest((string) json_encode([
            'version' => 1,
            'location' => ['bucket' => 'test-bucket', 'endpoint' => null, 'prefix' => 'site'],
            'objects' => ['../evil.mp3' => ['size' => 4, 'sha256' => $hash, 'source_sha256' => $hash, 'type' => 'a/b']],
            'retired' => [],
        ]));
        $this->site->store->seed('site/../evil.mp3', 'evil');

        $tester = $this->exec([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertFileDoesNotExist($this->site->root . '/evil.mp3');
        self::assertSame([], $this->site->store->calls());
    }

    public function testSymlinkedDirectoryCannotRedirectTheWriteOutsideSourceDir(): void
    {
        $outside = $this->site->root . '/outside';
        mkdir($outside);
        symlink($outside, $this->site->source . '/assets');

        $tester = $this->exec(['path' => ['assets/audio/a.mp3']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(['.', '..'], scandir($outside));
        self::assertStringContainsString('outside the source directory', $tester->getDisplay());
    }

    public function testUnusableManifestFails(): void
    {
        $this->site->rawManifest('nope');

        $tester = $this->exec([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $this->site->store->calls());
    }
}
