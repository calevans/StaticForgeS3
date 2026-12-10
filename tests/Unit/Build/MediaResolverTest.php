<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Build;

use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Build\MediaResolver;
use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Tests\TestCase;
use EICC\Utils\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class MediaResolverTest extends TestCase
{
    private const HASH = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
    private const CDN = 'https://cdn.example.com';

    private string $root;
    private string $source;
    private BuildState $state;
    private OffloadConfig $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sf3-resolver-' . bin2hex(random_bytes(6));
        $this->source = $this->root . '/content';
        mkdir($this->source . '/assets', 0755, true);
        $this->state = new BuildState();
        $this->config = new OffloadConfig(['mp3', 'mp4'], self::CDN, 'site', null);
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

    private function source(string $relative): void
    {
        $file = $this->source . '/' . $relative;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, 'x');
    }

    /**
     * @param list<string> $paths
     */
    private function manifest(array $paths): MediaManifest
    {
        $manifest = MediaManifest::load(
            $this->root . '/' . MediaManifest::FILENAME,
            new ManifestLocation('bkt', null, 'site'),
        );
        foreach ($paths as $path) {
            $manifest->put($path, new ManifestEntry(1, self::HASH, self::HASH, 'audio/mpeg'));
        }

        return $manifest;
    }
    private function resolver(MediaManifest $manifest, bool $isDeploy, ?Log $log = null): MediaResolver
    {
        $log ??= $this->createStub(Log::class);

        return new MediaResolver($this->source . '/', $manifest, $this->config, $isDeploy, $this->state, $log);
    }

    /**
     * @return Log&MockObject
     */
    private function neverLogging(): Log
    {
        $log = $this->createMock(Log::class);
        $log->expects(self::never())->method('log');

        return $log;
    }

    // Row 1 (unusable manifest) is not a resolver state: Feature installs no resolver at all.

    // Row 2

    public function testRow2ManifestedPathWithMissingSourceResolvesToUrlInNormalBuild(): void
    {
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), false);

        self::assertSame(self::CDN . '/site/assets/a.mp3', $resolver->resolve('assets/a.mp3'));
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testRow2ManifestedPathResolvesToUrlInDeployEvenWhenSourceExists(): void
    {
        $this->source('assets/a.mp3');
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), true);

        self::assertSame(self::CDN . '/site/assets/a.mp3', $resolver->resolve('assets/a.mp3'));
        self::assertSame([], $this->state->promised());
    }

    public function testRow2ManifestedPathWithMissingSourceResolvesToUrlInDeploy(): void
    {
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), true);

        self::assertSame(self::CDN . '/site/assets/a.mp3', $resolver->resolve('assets/a.mp3'));
    }

    public function testRow2AppliesEvenWhenExtensionIsNoLongerDesignated(): void
    {
        $this->config = new OffloadConfig(['mp4'], self::CDN, 'site', null);
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), false);

        self::assertSame(self::CDN . '/site/assets/a.mp3', $resolver->resolve('assets/a.mp3'));
    }

    public function testRow2UrlEncodesSegments(): void
    {
        $resolver = $this->resolver($this->manifest(['assets/my file.mp3']), true);

        self::assertSame(self::CDN . '/site/assets/my%20file.mp3', $resolver->resolve('assets/my file.mp3'));
    }

    // Row 3

    public function testRow3ManifestedPathWithSourceStaysLocalInNormalBuild(): void
    {
        $this->source('assets/a.mp3');
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), false, $this->neverLogging());

        self::assertNull($resolver->resolve('assets/a.mp3'));
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    // Row 4

    public function testRow4UnmanifestedDesignatedPathWithSourceIsPromisedInDeploy(): void
    {
        $this->source('assets/new.mp3');
        $resolver = $this->resolver($this->manifest([]), true, $this->neverLogging());

        self::assertSame(self::CDN . '/site/assets/new.mp3', $resolver->resolve('assets/new.mp3'));
        self::assertSame(['assets/new.mp3'], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testRow4DesignationIsCaseInsensitive(): void
    {
        $this->source('assets/LOUD.MP3');
        $resolver = $this->resolver($this->manifest([]), true);

        self::assertSame(self::CDN . '/site/assets/LOUD.MP3', $resolver->resolve('assets/LOUD.MP3'));
        self::assertSame(['assets/LOUD.MP3'], $this->state->promised());
    }

    // Row 5

    public function testRow5UnmanifestedDesignatedPathWithSourceStaysLocalInNormalBuild(): void
    {
        $this->source('assets/new.mp3');
        $resolver = $this->resolver($this->manifest([]), false, $this->neverLogging());

        self::assertNull($resolver->resolve('assets/new.mp3'));
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    // Row 6

    public function testRow6MissingSourceInNormalBuildIsUnresolvedAndWarnsOnce(): void
    {
        $log = $this->createMock(Log::class);
        $log->expects(self::once())
            ->method('log')
            ->with('WARNING', self::stringContains('assets/ghost.mp3'));
        $resolver = $this->resolver($this->manifest([]), false, $log);

        self::assertNull($resolver->resolve('assets/ghost.mp3'));
        self::assertNull($resolver->resolve('assets/ghost.mp3'));
        self::assertNull($resolver->resolve('assets/ghost.mp3'));
        self::assertSame(['assets/ghost.mp3'], $this->state->unresolved());
        self::assertSame([], $this->state->promised());
    }

    public function testRow6WarnsOncePerDistinctPath(): void
    {
        $log = $this->createMock(Log::class);
        $log->expects(self::exactly(2))->method('log')->with('WARNING', self::stringContains(".mp3"));
        $resolver = $this->resolver($this->manifest([]), false, $log);

        $resolver->resolve('assets/g1.mp3');
        $resolver->resolve('assets/g2.mp3');
        $resolver->resolve('assets/g1.mp3');
        $resolver->resolve('assets/g2.mp3');

        self::assertSame(['assets/g1.mp3', 'assets/g2.mp3'], $this->state->unresolved());
    }

    public function testRow6MissingSourceInDeployIsUnresolvedWithoutWarning(): void
    {
        $resolver = $this->resolver($this->manifest([]), true, $this->neverLogging());

        self::assertNull($resolver->resolve('assets/ghost.mp3'));
        self::assertSame(['assets/ghost.mp3'], $this->state->unresolved());
    }

    public function testRow6DirectoryAtSourcePathCountsAsMissing(): void
    {
        mkdir($this->source . '/assets/folder.mp3');
        $resolver = $this->resolver($this->manifest([]), true);

        self::assertNull($resolver->resolve('assets/folder.mp3'));
        self::assertSame(['assets/folder.mp3'], $this->state->unresolved());
    }

    // Row 7

    /**
     * @return array<string, array{bool}>
     */
    public static function modeProvider(): array
    {
        return ['normal build' => [false], 'deploy' => [true]];
    }

    #[DataProvider('modeProvider')]
    public function testRow7NonDesignatedPathIsUnchangedAndUnrecorded(bool $isDeploy): void
    {
        $this->source('assets/pic.jpg');
        $resolver = $this->resolver($this->manifest([]), $isDeploy, $this->neverLogging());

        self::assertNull($resolver->resolve('assets/pic.jpg'));
        self::assertNull($resolver->resolve('assets/missing.jpg'));
        self::assertNull($resolver->resolve('assets/noextension'));
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testRow7DoesNotTouchTheFilesystemForNonDesignatedPaths(): void
    {
        $this->source = $this->root . '/does-not-exist';
        $resolver = $this->resolver($this->manifest([]), true, $this->neverLogging());

        self::assertNull($resolver->resolve('assets/pic.jpg'));
        self::assertSame([], $this->state->unresolved());
    }

    // Invalid keys, memoisation

    /**
     * @return array<string, array{string}>
     */
    public static function hostilePathProvider(): array
    {
        return [
            'parent traversal' => ['../secret.mp3'],
            'embedded traversal' => ['assets/../../secret.mp3'],
            'absolute' => ['/etc/passwd.mp3'],
            'backslash' => ['assets\\a.mp3'],
            'empty' => [''],
        ];
    }

    #[DataProvider('hostilePathProvider')]
    public function testHostilePathsAreNeverResolvedOrRecorded(string $path): void
    {
        $resolver = $this->resolver($this->manifest([]), true, $this->neverLogging());

        self::assertNull($resolver->resolve($path));
        self::assertNull($resolver->resolveEvicted($path));
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testResultsAreMemoisedPerResolver(): void
    {
        $resolver = $this->resolver($this->manifest([]), false);

        self::assertNull($resolver->resolve('assets/late.mp3'));
        $this->source('assets/late.mp3');

        self::assertNull($resolver->resolve('assets/late.mp3'));
        self::assertSame(['assets/late.mp3'], $this->state->unresolved());
    }

    public function testInvalidKeysAreMemoisedAsNullWithoutTouchingState(): void
    {
        $resolver = $this->resolver($this->manifest([]), true);

        self::assertNull($resolver->resolve('../x.mp3'));
        self::assertNull($resolver->resolve('../x.mp3'));
        self::assertSame([], $this->state->unresolved());
        self::assertSame([], $this->state->promised());
    }

    public function testPromisedPathIsMemoisedAsUrl(): void
    {
        $this->source('assets/new.mp3');
        $resolver = $this->resolver($this->manifest([]), true);
        $first = $resolver->resolve('assets/new.mp3');
        unlink($this->source . '/assets/new.mp3');

        self::assertSame($first, $resolver->resolve('assets/new.mp3'));
        self::assertSame(['assets/new.mp3'], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testAFreshResolverForgetsEarlierResults(): void
    {
        $this->resolver($this->manifest([]), false)->resolve('assets/late.mp3');
        $this->source('assets/late.mp3');

        $this->resolver($this->manifest([]), true)->resolve('assets/late.mp3');

        self::assertSame(['assets/late.mp3'], $this->state->promised());
    }

    // resolveEvicted: rows 2-3 only

    public function testResolveEvictedReturnsUrlForManifestedPathWithMissingSource(): void
    {
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), false);

        self::assertSame(self::CDN . '/site/assets/a.mp3', $resolver->resolveEvicted('assets/a.mp3'));
    }

    public function testResolveEvictedLeavesManifestedPathWithSourceAlonePreviewInNormalBuild(): void
    {
        $this->source('assets/a.mp3');
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), false);

        self::assertNull($resolver->resolveEvicted('assets/a.mp3'));
    }

    public function testResolveEvictedReturnsUrlInDeployEvenWithSource(): void
    {
        $this->source('assets/a.mp3');
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), true);

        self::assertSame(self::CDN . '/site/assets/a.mp3', $resolver->resolveEvicted('assets/a.mp3'));
    }

    public function testResolveEvictedIgnoresUnmanifestedPathsAndRecordsNothing(): void
    {
        $this->source('assets/new.mp3');
        $resolver = $this->resolver($this->manifest([]), true, $this->neverLogging());

        self::assertNull($resolver->resolveEvicted('assets/new.mp3'));
        self::assertNull($resolver->resolveEvicted('assets/ghost.mp3'));
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testResolveQuietlyLeavesUnknownPathsAloneAndRecordsNothing(): void
    {
        $this->source('assets/page.html');
        $resolver = $this->resolver($this->manifest([]), false, $this->neverLogging());

        self::assertNull($resolver->resolveQuietly('assets/ghost.mp3'));
        self::assertNull($resolver->resolveQuietly('assets/page.html'));
        self::assertNull($resolver->resolveQuietly('../etc/passwd'));
        self::assertSame([], $this->state->unresolved());
    }

    public function testResolveQuietlyDoesNotMemoiseUnknownPaths(): void
    {
        $resolver = $this->resolver($this->manifest([]), false);

        $resolver->resolveQuietly('assets/ghost.mp3');
        $resolver->resolve('assets/ghost.mp3');

        self::assertSame(['assets/ghost.mp3'], $this->state->unresolved());
    }

    public function testResolveQuietlyRewritesAManifestedPathWhoseSourceIsGone(): void
    {
        $resolver = $this->resolver($this->manifest(['assets/a.mp3']), false);

        self::assertSame(self::CDN . '/site/assets/a.mp3', $resolver->resolveQuietly('assets/a.mp3'));
    }

    public function testResolveQuietlyPromisesADesignatedSourceFileInDeploy(): void
    {
        $this->source('assets/new.mp3');
        $resolver = $this->resolver($this->manifest([]), true);

        self::assertSame(self::CDN . '/site/assets/new.mp3', $resolver->resolveQuietly('assets/new.mp3'));
        self::assertSame(['assets/new.mp3'], $this->state->promised());
    }
}
