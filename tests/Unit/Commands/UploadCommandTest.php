<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Commands;

use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Commands\UploadCommand;
use Calevans\StaticForgeS3\Tests\Support\FakeSiteRenderer;
use Calevans\StaticForgeS3\Tests\Support\SiteFixture;
use Calevans\StaticForgeS3\Tests\TestCase;
use EICC\Utils\Log;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The real render (core Application::generate) is left to the end-to-end run; here the renderer hands over a
 * prepared build root, which is exactly the seam UploadCommand uses.
 */
final class UploadCommandTest extends TestCase
{
    private SiteFixture $site;
    private BuildState $state;

    protected function setUp(): void
    {
        $this->site = new SiteFixture();
        $this->state = new BuildState();
    }

    protected function tearDown(): void
    {
        $this->site->cleanup();
    }

    private function published(string $path, string $body): void
    {
        $this->site->write($this->site->source . '/' . $path, $body);
        $this->site->write($this->site->build . '/' . $path, $body);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function exec(array $input = [], ?FakeSiteRenderer $renderer = null): CommandTester
    {
        $command = new UploadCommand(
            $this->site->setup,
            $renderer ?? new FakeSiteRenderer($this->site->build),
            $this->state,
            $this->createMock(Log::class),
        );
        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    public function testUploadsRecordsAndRemovesTheLocalCopy(): void
    {
        $this->published('assets/a.mp3', 'audio');
        $this->site->write($this->site->source . '/unpublished.mp3', 'never built');
        $this->state->recordDuration('assets/a.mp3', '00:01:00');

        $tester = $this->exec();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('audio', $this->site->store->body('site/assets/a.mp3'));
        self::assertFileDoesNotExist($this->site->source . '/assets/a.mp3');
        self::assertFileExists($this->site->source . '/unpublished.mp3');

        $manifest = json_decode($this->site->manifestJson(), true);
        self::assertSame('00:01:00', $manifest['objects']['assets/a.mp3']['duration']);
        $display = $tester->getDisplay();
        self::assertStringContainsString('uploaded   assets/a.mp3', $display);
        self::assertStringContainsString('not in the build, not offloaded: unpublished.mp3', $display);
        self::assertStringContainsString(
            '1 uploaded, 0 unchanged, 1 local copies removed, 0 kept, 1 designated',
            $display,
        );
    }

    public function testKeepLeavesTheLocalCopy(): void
    {
        $this->published('a.mp3', 'audio');

        $tester = $this->exec(['--keep' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertFileExists($this->site->source . '/a.mp3');
        self::assertTrue($this->site->store->has('site/a.mp3'));
    }

    public function testChangedSourceFailsWithoutReplaceAndUploadsWithIt(): void
    {
        $this->site->manifest(['a.mp3' => 'old']);
        $this->site->store->seed('site/a.mp3', 'old');
        $this->published('a.mp3', 'new');

        $tester = $this->exec();
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('media:upload --replace a.mp3', $tester->getDisplay());
        self::assertSame('old', $this->site->store->body('site/a.mp3'));
        self::assertFileExists($this->site->source . '/a.mp3');

        $tester = $this->exec(['--replace' => ['/a.mp3']]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('new', $this->site->store->body('site/a.mp3'));
    }

    public function testReplaceOfAPathWithoutALocalSourceFailsWithoutTouchingS3(): void
    {
        $this->site->manifest(['a.mp3' => 'old']);
        $this->site->store->seed('site/a.mp3', 'old');
        $this->published('b.mp3', 'other');

        $tester = $this->exec(['--replace' => ['a.mp3']]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('not found: a.mp3', $tester->getDisplay());
        self::assertSame('old', $this->site->store->body('site/a.mp3'));
        self::assertFileExists($this->site->source . '/b.mp3');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidReplace(): array
    {
        return [
            'dotdot' => ['../x.mp3'],
            'empty segment' => ['a//b.mp3'],
            'empty' => [''],
            'backslash' => ['a\\b.mp3'],
            'slash' => ['/'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidReplace')]
    public function testInvalidReplaceFailsBeforeRendering(string $value): void
    {
        $this->published('a.mp3', 'audio');
        $renderer = new FakeSiteRenderer($this->site->build);

        $tester = $this->exec(['--replace' => [$value]], $renderer);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(0, $renderer->renders);
        self::assertSame([], $this->site->store->calls());
    }

    public function testAnotherMediaOperationHoldingTheLockFailsTheRunBeforeRendering(): void
    {
        $this->published('a.mp3', 'audio');
        $renderer = new FakeSiteRenderer($this->site->build);
        $lock = $this->site->holdLock();

        try {
            $tester = $this->exec([], $renderer);
        } finally {
            fclose($lock);
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Another media operation is running', $tester->getDisplay());
        self::assertSame(0, $renderer->renders);
        self::assertSame([], $this->site->store->calls());
        self::assertFileExists($this->site->source . '/a.mp3');
    }

    public function testTheLockIsReleasedAfterARunSoTheNextRunCanTakeIt(): void
    {
        $this->published('a.mp3', 'audio');

        self::assertSame(Command::SUCCESS, $this->exec()->getStatusCode());

        fclose($this->site->holdLock());
    }

    public function testTheLockIsReleasedAfterAFailedRun(): void
    {
        $this->published('a.mp3', 'audio');
        $this->site->store->failOn('put');

        self::assertSame(Command::FAILURE, $this->exec()->getStatusCode());

        fclose($this->site->holdLock());
    }

    public function testUnusableManifestRendersNothingAndDeletesNothing(): void
    {
        $this->published('a.mp3', 'audio');
        $this->site->rawManifest('{broken');
        $renderer = new FakeSiteRenderer($this->site->build);

        $tester = $this->exec([], $renderer);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(0, $renderer->renders);
        self::assertSame([], $this->site->store->calls());
        self::assertFileExists($this->site->source . '/a.mp3');
    }

    public function testLocationMismatchFailsWithoutDeleting(): void
    {
        $this->published('a.mp3', 'audio');
        $this->site->manifest([], [], 'another-bucket');

        $tester = $this->exec();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $this->site->store->calls());
        self::assertFileExists($this->site->source . '/a.mp3');
    }

    public function testUnconfiguredFails(): void
    {
        $site = new SiteFixture(null);
        try {
            $tester = new CommandTester(new UploadCommand(
                $site->setup,
                new FakeSiteRenderer($site->build),
                $this->state,
                $this->createMock(Log::class),
            ));

            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertStringContainsString('not configured', $tester->getDisplay());
        } finally {
            $site->cleanup();
        }
    }

    public function testRenderFailureIsReportedAndNothingIsUploaded(): void
    {
        $this->published('a.mp3', 'audio');

        $tester = $this->exec([], new FakeSiteRenderer(null, 'Site generation failed'));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Site generation failed', $tester->getDisplay());
        self::assertSame([], $this->site->store->calls());
        self::assertFileExists($this->site->source . '/a.mp3');
    }

    public function testUploadFailureFailsAndKeepsTheLocalCopy(): void
    {
        $this->published('a.mp3', 'audio');
        $this->site->store->failOn('put', 'S3 down');

        $tester = $this->exec();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('S3 down', $tester->getDisplay());
        self::assertFileExists($this->site->source . '/a.mp3');
    }
}
