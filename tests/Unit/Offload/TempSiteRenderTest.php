<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Offload;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Offload\TempSiteRender;
use Calevans\StaticForgeS3\Tests\TestCase;
use EICC\StaticForge\Core\ErrorHandler;
use EICC\StaticForge\Core\EventManager;
use EICC\StaticForge\Core\FeatureManager;
use EICC\StaticForge\Core\FileDiscovery;
use EICC\StaticForge\Core\FileProcessor;
use EICC\StaticForge\Core\OutputWriter;
use EICC\Utils\Container;
use EICC\Utils\Log;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * A real core Application cannot render twice on one container, and a full render needs a whole site. These
 * tests give the real Application a container whose heavy collaborators (feature loading, discovery, file
 * processing) are mocks, so only TempSiteRender's own judgement and cleanup are exercised. A genuine render is
 * left to the end-to-end phase.
 */
final class TempSiteRenderTest extends TestCase
{
    private string $root;
    private string $original;
    private Container $container;
    private ErrorHandler $errors;
    private MockObject&FeatureManager $features;
    private MockObject&FileProcessor $processor;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sf3-render-' . bin2hex(random_bytes(6));
        $this->original = $this->root . '/public';
        mkdir($this->original, 0755, true);
        mkdir($this->root . '/tmp', 0755, true);

        $this->container = new Container();
        $this->container->add('logger', $this->createMock(Log::class));
        $this->container->add(EventManager::class, new EventManager());
        $this->features = $this->createMock(FeatureManager::class);
        $this->container->add(FeatureManager::class, $this->features);
        $this->container->add(FileDiscovery::class, $this->createMock(FileDiscovery::class));
        $this->processor = $this->createMock(FileProcessor::class);
        $this->container->add(FileProcessor::class, $this->processor);
        $this->container->add(OutputWriter::class, $this->createMock(OutputWriter::class));
        $this->errors = new ErrorHandler($this->container);
        $this->container->add(ErrorHandler::class, $this->errors);

        $this->container->setVariable('OUTPUT_DIR', $this->original);
        $this->container->setVariable('SOURCE_DIR', $this->root . '/content');
        $this->container->setVariable('TMP_DIR', $this->root . '/tmp');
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

    private function assertNoTempDirsLeft(): void
    {
        self::assertSame([], glob($this->root . '/tmp/staticforge_s3_*'));
        self::assertSame($this->original, $this->container->getVariable('OUTPUT_DIR'));
    }

    public function testRenderHandsTheCallbackAPrivateOutputDirAndReturnsItsResult(): void
    {
        $seen = [];

        $result = (new TempSiteRender($this->container))->render(function (string $dir) use (&$seen): string {
            $seen = [
                'dir' => $dir,
                'exists' => is_dir($dir),
                'output' => $this->container->getVariable('OUTPUT_DIR'),
                'perms' => fileperms($dir) & 0777,
            ];

            return 'callback-result';
        });

        self::assertSame('callback-result', $result);
        self::assertStringStartsWith($this->root . '/tmp/staticforge_s3_', $seen['dir']);
        self::assertTrue($seen['exists']);
        self::assertSame($seen['dir'], $seen['output']);
        self::assertSame(0700, $seen['perms']);
        $this->assertNoTempDirsLeft();
    }

    public function testRenderRemovesTheTempDirAndItsContentsAfterTheCallback(): void
    {
        $probe = new \stdClass();
        $probe->dir = null;

        (new TempSiteRender($this->container))->render(function (string $d) use ($probe): void {
            $probe->dir = $d;
            mkdir($d . '/assets/deep', 0755, true);
            file_put_contents($d . '/assets/deep/a.mp3', 'x');
            file_put_contents($d . '/index.html', 'x');
        });

        self::assertIsString($probe->dir);
        self::assertDirectoryDoesNotExist($probe->dir);
        $this->assertNoTempDirsLeft();
    }

    public function testRenderFallsBackToTheSystemTempDirWhenNoTmpDirIsSet(): void
    {
        $this->container->updateVariable('TMP_DIR', '');
        $probe = new \stdClass();
        $probe->dir = null;

        (new TempSiteRender($this->container))->render(function (string $d) use ($probe): void {
            $probe->dir = $d;
        });

        self::assertIsString($probe->dir);
        self::assertStringStartsWith(sys_get_temp_dir() . '/staticforge_s3_', $probe->dir);
        self::assertDirectoryDoesNotExist($probe->dir);
    }

    public function testRenderRestoresOutputDirAndRemovesTheTempDirWhenTheCallbackThrows(): void
    {
        $probe = new \stdClass();
        $probe->dir = null;
        $probe->explode = true;

        $caught = null;
        try {
            (new TempSiteRender($this->container))->render(function (string $d) use ($probe): void {
                $probe->dir = $d;
                file_put_contents($d . '/partial.mp3', 'x');

                if ($probe->explode) {
                    throw new \LogicException('callback failed');
                }
            });
        } catch (\LogicException $e) {
            $caught = $e;
        }

        self::assertSame('callback failed', $caught?->getMessage());

        self::assertIsString($probe->dir);
        self::assertDirectoryDoesNotExist($probe->dir);
        $this->assertNoTempDirsLeft();
    }

    public function testRenderRestoresOutputDirWhenGenerationThrowsAnError(): void
    {
        $this->features->method('loadFeatures')->willThrowException(new \Error('boom'));
        $probe = new \stdClass();
        $probe->called = false;

        try {
            (new TempSiteRender($this->container))->render(function () use ($probe): void {
                $probe->called = true;
            });
            self::fail('Expected the error to propagate');
        } catch (\Error $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertFalse($probe->called);
        $this->assertNoTempDirsLeft();
    }

    public function testRenderThrowsWhenGenerationReportsACriticalFailure(): void
    {
        $this->features->method('loadFeatures')->willThrowException(new \RuntimeException('cannot load features'));
        $probe = new \stdClass();
        $probe->called = false;

        try {
            (new TempSiteRender($this->container))->render(function () use ($probe): void {
                $probe->called = true;
            });
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('Site generation failed', $e->getMessage());
        }

        self::assertFalse($probe->called);
        $this->assertNoTempDirsLeft();
    }

    public function testRenderThrowsNamingTheFirstFileThatFailedToRender(): void
    {
        $this->processor->method('processFiles')->willReturnCallback(function (): void {
            $this->errors->handleFileError(new \RuntimeException('bad template'), 'content/bad.md', 'render');
            $this->errors->handleFileError(new \RuntimeException('bad template'), 'content/worse.md', 'render');
        });
        $probe = new \stdClass();
        $probe->called = false;

        try {
            (new TempSiteRender($this->container))->render(function () use ($probe): void {
                $probe->called = true;
            });
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('2 file(s) failed to render: content/bad.md', $e->getMessage());
        }

        self::assertFalse($probe->called);
        $this->assertNoTempDirsLeft();
    }

    public function testRenderSucceedsWhenGenerationRecordsNoFailures(): void
    {
        $this->processor->method('processFiles')->willReturnCallback(function (): void {
            $this->errors->recordFileSuccess('content/ok.md');
        });

        $result = (new TempSiteRender($this->container))->render(static fn (string $dir): bool => is_dir($dir));

        self::assertTrue($result);
        $this->assertNoTempDirsLeft();
    }

    public function testRenderThrowsWhenOutputDirIsNotSet(): void
    {
        $this->container->updateVariable('OUTPUT_DIR', '');

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('OUTPUT_DIR is not set');

        (new TempSiteRender($this->container))->render(static fn (string $dir): bool => true);
    }

    public function testRenderThrowsWhenOutputDirIsMissingFromTheContainer(): void
    {
        $this->container->removeVariable('OUTPUT_DIR');

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('OUTPUT_DIR is not set');

        (new TempSiteRender($this->container))->render(static fn (string $dir): bool => true);
    }
}
