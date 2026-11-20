<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Commands;

use Calevans\StaticForgeS3\Commands\StatusCommand;
use Calevans\StaticForgeS3\Tests\Support\SiteFixture;
use Calevans\StaticForgeS3\Tests\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class StatusCommandTest extends TestCase
{
    private SiteFixture $site;

    protected function setUp(): void
    {
        $this->site = new SiteFixture();
    }

    protected function tearDown(): void
    {
        $this->site->cleanup();
    }

    private function exec(): CommandTester
    {
        $tester = new CommandTester(new StatusCommand($this->site->setup));
        $tester->execute([]);

        return $tester;
    }

    public function testConsistentStateReportsEverythingAndSucceeds(): void
    {
        $this->site->manifest(['a.mp3' => 'aaaa', 'kept.mp3' => 'kk'], ['old.mp3']);
        $this->site->write($this->site->source . '/kept.mp3', 'kk');
        $this->site->write($this->site->source . '/new.mp3', 'new');
        $this->site->write($this->site->source . '/readme.txt', 'ignored');
        $this->site->store->seed('site/a.mp3', 'aaaa');
        $this->site->store->seed('site/kept.mp3', 'kk');
        $this->site->store->seed('site/old.mp3', 'old');
        $this->site->store->seed('site/orphan.mp3', 'x');
        $this->site->store->seed('site/orphan.txt', 'x');
        $this->site->store->seed('other-site/z.mp3', 'x');

        $tester = $this->exec();
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString("Designated local files not yet in S3: 1\n  new.mp3", $display);
        self::assertStringContainsString('2 object(s), 6 bytes', $display);
        self::assertStringContainsString("still present locally: 1\n  kept.mp3", $display);
        self::assertStringContainsString("not in the manifest (information only): 1\n  orphan.mp3", $display);
        self::assertStringContainsString("Retired but still in the bucket (run media:prune): 1\n  old.mp3", $display);
        self::assertStringNotContainsString('z.mp3', $display);
        self::assertSame(['list:site/'], $this->site->store->calls());
    }

    public function testObjectMissingFromBucketFails(): void
    {
        $this->site->manifest(['a.mp3' => 'aaaa', 'b.mp3' => 'bbbb']);
        $this->site->store->seed('site/a.mp3', 'aaaa');

        $tester = $this->exec();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("(broken links on the live site): 1\n  b.mp3", $tester->getDisplay());
    }

    public function testBucketFailureFails(): void
    {
        $this->site->manifest(['a.mp3' => 'aaaa']);
        $this->site->store->failOn('list', 'AccessDenied');

        $tester = $this->exec();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('AccessDenied', $tester->getDisplay());
    }

    public function testUnusableManifestFailsWithoutTouchingTheBucket(): void
    {
        $this->site->rawManifest('[]');

        $tester = $this->exec();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $this->site->store->calls());
    }

    public function testControlCharactersInBucketKeysAreNeutralised(): void
    {
        $this->site->manifest([]);
        $this->site->store->seed("site/evil\x1b[2Jname.mp3", 'x');

        $display = $this->exec()->getDisplay();

        self::assertStringNotContainsString("\x1b", $display);
        self::assertStringContainsString('evil?[2Jname.mp3', $display);
    }

    public function testNumericBucketKeysDoNotBreakTheListing(): void
    {
        $this->site->cleanup();
        $this->site = new SiteFixture(['extensions' => ['mp3'], 'prefix' => '']);
        $this->site->rawManifest(
            '{"version":1,"location":{"bucket":"test-bucket","endpoint":null,"prefix":""},'
            . '"objects":{},"retired":[]}'
        );
        $this->site->store->seed('123', 'x');
        $this->site->store->seed('456.mp3', 'x');

        $tester = $this->exec();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString("not in the manifest (information only): 1\n  456.mp3", $tester->getDisplay());
    }

    public function testLeftoverTemporaryFilesAreListedAndNotDeleted(): void
    {
        $this->site->manifest([]);
        $download = $this->site->source . '/assets/.s3-download-abc123';
        $manifest = $this->site->root . '/.s3-media-xyz789';
        $this->site->write($download, 'partial');
        $this->site->write($manifest, '{');
        $this->site->write($this->site->source . '/assets/.hidden', 'unrelated');
        $this->site->write($this->site->root . '/vendor/.s3-media-deep', 'not scanned');

        $tester = $this->exec();
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString("Leftover temporary files (safe to delete): 2\n", $display);
        self::assertStringContainsString('  ' . $download, $display);
        self::assertStringContainsString('  ' . $manifest, $display);
        self::assertStringNotContainsString('.hidden', $display);
        self::assertStringNotContainsString('deep', $display);
        self::assertFileExists($download);
        self::assertFileExists($manifest);
    }

    public function testNoLeftoversReportsZero(): void
    {
        $this->site->manifest([]);

        self::assertStringContainsString('Leftover temporary files (safe to delete): 0', $this->exec()->getDisplay());
    }
}
