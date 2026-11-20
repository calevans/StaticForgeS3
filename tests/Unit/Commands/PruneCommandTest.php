<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Commands;

use Calevans\StaticForgeS3\Commands\PruneCommand;
use Calevans\StaticForgeS3\Tests\Support\SiteFixture;
use Calevans\StaticForgeS3\Tests\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PruneCommandTest extends TestCase
{
    private SiteFixture $site;

    protected function setUp(): void
    {
        $this->site = new SiteFixture();
        $this->site->manifest(['live.mp3' => 'live'], ['old.mp3', 'gone/older.mp3']);
        $this->site->store->seed('site/live.mp3', 'live');
        $this->site->store->seed('site/old.mp3', 'old');
        $this->site->store->seed('site/gone/older.mp3', 'older');
        $this->site->store->seed('site/stray.mp3', 'stray');
    }

    protected function tearDown(): void
    {
        $this->site->cleanup();
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new PruneCommand($this->site->setup));
    }

    public function testWithoutForceListsAndDeletesNothing(): void
    {
        $before = $this->site->manifestJson();
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('would delete site/old.mp3', $tester->getDisplay());
        self::assertStringContainsString('would delete site/gone/older.mp3', $tester->getDisplay());
        self::assertSame(
            ['site/gone/older.mp3', 'site/live.mp3', 'site/old.mp3', 'site/stray.mp3'],
            $this->site->store->keys(),
        );
        self::assertSame($before, $this->site->manifestJson());
    }

    public function testBothModesPrintTheLocationThatWouldBeAffected(): void
    {
        foreach ([[], ['--force' => true]] as $input) {
            $tester = $this->tester();
            $tester->execute($input);

            self::assertStringContainsString(
                'Location: bucket "test-bucket", endpoint "", prefix "site"',
                $tester->getDisplay(),
            );
        }
    }

    public function testARetiredPathThatIsNotADesignatedExtensionRefusesInBothModesAndDeletesNothing(): void
    {
        $this->site->manifest(['live.mp3' => 'live'], ['old.mp3', 'wp-config.php', '.mp3']);
        $before = $this->site->manifestJson();

        foreach ([[], ['--force' => true]] as $input) {
            $tester = $this->tester();

            self::assertSame(Command::FAILURE, $tester->execute($input));
            self::assertStringContainsString('Refusing to prune', $tester->getDisplay());
            self::assertStringContainsString('wp-config.php', $tester->getDisplay());
            self::assertStringContainsString('.mp3', $tester->getDisplay());
            self::assertStringNotContainsString('would delete', $tester->getDisplay());
        }

        self::assertCount(4, $this->site->store->keys());
        self::assertSame([], $this->site->store->calls());
        self::assertSame($before, $this->site->manifestJson());
    }

    public function testForceRefusesWhileAnotherMediaOperationHoldsTheLock(): void
    {
        $lock = $this->site->holdLock();
        $before = $this->site->manifestJson();
        $tester = $this->tester();

        try {
            self::assertSame(Command::FAILURE, $tester->execute(['--force' => true]));
        } finally {
            fclose($lock);
        }

        self::assertStringContainsString('Another media operation is running', $tester->getDisplay());
        self::assertCount(4, $this->site->store->keys());
        self::assertSame($before, $this->site->manifestJson());
    }

    public function testForceReleasesTheLockWhenItIsDone(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--force' => true]));

        $lock = $this->site->holdLock();
        fclose($lock);
    }

    public function testTheListModeNeverNeedsTheLock(): void
    {
        $lock = $this->site->holdLock();
        $tester = $this->tester();

        try {
            self::assertSame(Command::SUCCESS, $tester->execute([]));
        } finally {
            fclose($lock);
        }
    }

    public function testForceDeletesOnlyRetiredKeysAndPurgesThem(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--force' => true]));
        self::assertSame(['site/live.mp3', 'site/stray.mp3'], $this->site->store->keys());

        $manifest = json_decode($this->site->manifestJson(), true);
        self::assertSame([], $manifest['retired']);
        self::assertArrayHasKey('live.mp3', $manifest['objects']);
        self::assertStringContainsString('2 deleted, 0 failed', $tester->getDisplay());
    }

    public function testPartialFailureKeepsFailedKeyRetiredAndFails(): void
    {
        $this->site->store->failDeleteOf('site/old.mp3');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--force' => true]));
        self::assertTrue($this->site->store->has('site/old.mp3'));
        self::assertFalse($this->site->store->has('site/gone/older.mp3'));

        $manifest = json_decode($this->site->manifestJson(), true);
        self::assertSame(['old.mp3'], $manifest['retired']);
    }

    public function testNothingRetiredIsASuccessWithNoCalls(): void
    {
        $this->site->manifest(['live.mp3' => 'live']);
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--force' => true]));
        self::assertSame([], $this->site->store->calls());
    }

    public function testUnusableManifestRefusesAndDeletesNothing(): void
    {
        $this->site->rawManifest('{not json');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--force' => true]));
        self::assertCount(4, $this->site->store->keys());
        self::assertSame([], $this->site->store->calls());
    }

    public function testLocationMismatchRefuses(): void
    {
        $this->site->manifest([], ['old.mp3'], 'another-bucket');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--force' => true]));
        self::assertStringContainsString('another-bucket', $tester->getDisplay());
        self::assertTrue($this->site->store->has('site/old.mp3'));
    }

    public function testUnconfiguredFails(): void
    {
        $site = new SiteFixture(null);
        try {
            $tester = new CommandTester(new PruneCommand($site->setup));

            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertStringContainsString('not configured', $tester->getDisplay());
        } finally {
            $site->cleanup();
        }
    }
}
