<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Offload;

use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Offload\SourceTree;
use Calevans\StaticForgeS3\Tests\TestCase;

final class SourceTreeTest extends TestCase
{
    private string $root;
    private string $source;
    private string $build;
    private SourceTree $tree;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sf3-tree-' . bin2hex(random_bytes(6));
        $this->source = $this->root . '/content';
        $this->build = $this->root . '/public';
        mkdir($this->source, 0755, true);
        mkdir($this->build, 0755, true);
        $config = new OffloadConfig(['mp3', 'mp4'], 'https://c.test', '', null);
        $this->tree = new SourceTree($this->source . '/', $config);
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

    private function touchFile(string $file): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, 'x');
    }

    public function testRootAndPathForNormaliseTheTrailingSlash(): void
    {
        self::assertSame($this->source, $this->tree->root());
        self::assertSame($this->source . '/assets/a.mp3', $this->tree->pathFor('assets/a.mp3'));
    }

    public function testIsOffloadableRequiresADesignatedExtensionAndARegularSourceFile(): void
    {
        $this->touchFile($this->source . '/assets/a.mp3');
        $this->touchFile($this->source . '/assets/b.TXT');
        $this->touchFile($this->source . '/assets/loud.MP3');

        self::assertTrue($this->tree->isOffloadable('assets/a.mp3'));
        self::assertTrue($this->tree->isOffloadable('assets/loud.MP3'));
        self::assertFalse($this->tree->isOffloadable('assets/b.TXT'));
        self::assertFalse($this->tree->isOffloadable('assets/missing.mp3'));
    }

    public function testIsOffloadableRejectsHiddenFilesDirectoriesAndInvalidKeys(): void
    {
        $this->touchFile($this->source . '/assets/.mp3');
        mkdir($this->source . '/dir.mp3');

        self::assertFalse($this->tree->isOffloadable('assets/.mp3'));
        self::assertFalse($this->tree->isOffloadable('dir.mp3'));
        self::assertFalse($this->tree->isOffloadable('../content/assets/a.mp3'));
        self::assertFalse($this->tree->isOffloadable('/assets/a.mp3'));
        self::assertFalse($this->tree->isOffloadable(''));
    }

    public function testIsOffloadableRejectsSymlinks(): void
    {
        $this->touchFile($this->root . '/real.mp3');
        symlink($this->root . '/real.mp3', $this->source . '/link.mp3');

        self::assertFalse($this->tree->isOffloadable('link.mp3'));
    }

    public function testOffloadableInListsOnlyBuildFilesWithASourceSorted(): void
    {
        foreach (['b/two.mp3', 'a/one.mp4', 'solo.mp3'] as $path) {
            $this->touchFile($this->source . '/' . $path);
            $this->touchFile($this->build . '/' . $path);
        }
        $this->touchFile($this->build . '/generated.mp3');
        $this->touchFile($this->build . '/index.html');
        $this->touchFile($this->source . '/source-only.mp3');

        self::assertSame(['a/one.mp4', 'b/two.mp3', 'solo.mp3'], $this->tree->offloadableIn($this->build));
    }

    public function testOffloadableInIsEmptyWhenTheBuildDirectoryDoesNotExist(): void
    {
        self::assertSame([], $this->tree->offloadableIn($this->root . '/nope'));
    }

    public function testDesignatedSourcesListsEveryDesignatedSourceFile(): void
    {
        $this->touchFile($this->source . '/b/two.mp3');
        $this->touchFile($this->source . '/a.mp4');
        $this->touchFile($this->source . '/note.txt');
        $this->touchFile($this->source . '/.hidden.mp3');

        self::assertSame(['a.mp4', 'b/two.mp3'], $this->tree->designatedSources());
    }

    public function testAFileBehindASymlinkedDirectoryIsNotOffloadableEvenThoughTheFileItselfIsNotALink(): void
    {
        $this->touchFile($this->root . '/outside/x.mp3');
        symlink($this->root . '/outside', $this->source . '/linked');
        $this->touchFile($this->build . '/linked/x.mp3');

        self::assertFalse($this->tree->isOffloadable('linked/x.mp3'));
        self::assertSame([], $this->tree->offloadableIn($this->build));
        self::assertSame([], $this->tree->designatedSources());
    }

    public function testASymlinkedSourceRootIsFineBecauseBothSidesAreResolved(): void
    {
        $this->touchFile($this->root . '/real-content/a.mp3');
        symlink($this->root . '/real-content', $this->root . '/linked-content');
        $tree = new SourceTree($this->root . '/linked-content', new OffloadConfig(['mp3'], 'https://c.test', '', null));

        self::assertTrue($tree->isOffloadable('a.mp3'));
    }

    public function testContainsAcceptsTheRootAndFilesInsideAndRejectsSiblingsAndMissingPaths(): void
    {
        $this->touchFile($this->source . '/a/b.mp3');
        $this->touchFile($this->root . '/content-evil/b.mp3');

        self::assertTrue($this->tree->contains($this->source));
        self::assertTrue($this->tree->contains($this->source . '/a'));
        self::assertTrue($this->tree->contains($this->source . '/a/b.mp3'));
        self::assertFalse($this->tree->contains($this->root . '/content-evil/b.mp3'));
        self::assertFalse($this->tree->contains($this->root));
        self::assertFalse($this->tree->contains($this->source . '/a/missing.mp3'));
    }

    public function testDesignatedSourcesSkipsSymlinks(): void
    {
        $this->touchFile($this->root . '/real.mp3');
        symlink($this->root . '/real.mp3', $this->source . '/link.mp3');

        self::assertSame([], $this->tree->designatedSources());
    }
}
