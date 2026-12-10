<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Build;

use Calevans\Gallery\Events\CollectImagesEvent;
use Calevans\StaticForgeS3\Build\GalleryImages;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Tests\TestCase;

final class GalleryImagesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sf3-gallery-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        rmdir($this->root);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $retired
     */
    private function images(array $paths, array $retired = [], string $prefix = 'site'): GalleryImages
    {
        $manifest = MediaManifest::load(
            $this->root . '/' . MediaManifest::FILENAME,
            new ManifestLocation('bucket', null, $prefix),
        );
        $entry = new ManifestEntry(3, str_repeat('a', 64), str_repeat('a', 64), 'image/jpeg');
        foreach ($paths as $path) {
            $manifest->put($path, $entry);
        }
        foreach ($retired as $path) {
            $manifest->put($path, $entry);
            $manifest->retire($path);
        }

        return new GalleryImages($manifest);
    }

    /**
     * @param list<string> $files
     */
    private function collect(GalleryImages $images, string $galleryPath, array $files = []): CollectImagesEvent
    {
        $event = new CollectImagesEvent($galleryPath, $files);
        $images->addOffloaded($event);

        return $event;
    }

    public function testAddsKeysUnderTheGalleryPathAsPathsRelativeToIt(): void
    {
        $event = $this->collect(
            $this->images(['assets/images/trip/a.jpg', 'assets/images/trip/b.png', 'assets/other/c.jpg']),
            'assets/images/trip',
        );

        self::assertSame(['a.jpg', 'b.png'], $event->files);
    }

    public function testAddsNestedKeysWithTheirSubfolder(): void
    {
        $event = $this->collect(
            $this->images(['assets/images/trip/day1/a.jpg', 'assets/images/trip/day1/deep/b.jpg']),
            'assets/images/trip',
        );

        self::assertSame(['day1/a.jpg', 'day1/deep/b.jpg'], $event->files);
    }

    public function testNeverAddsKeysFromSiblingPathsThatShareAPrefix(): void
    {
        $event = $this->collect(
            $this->images([
                'assets/images/kathy/a.jpg',
                'assets/images/kathy-selfies/x.jpg',
                'assets/images/kathy.jpg',
            ]),
            'assets/images/kathy',
        );

        self::assertSame(['a.jpg'], $event->files);
    }

    public function testRetiredEntriesAreNotAdded(): void
    {
        $event = $this->collect(
            $this->images(['assets/trip/a.jpg'], ['assets/trip/old.jpg']),
            'assets/trip',
        );

        self::assertSame(['a.jpg'], $event->files);
    }

    public function testFilesTheEventAlreadyListsAreKeptAndTheOffloadedOnesAreAppended(): void
    {
        $event = $this->collect($this->images(['assets/trip/b.jpg']), 'assets/trip', ['a.jpg']);

        self::assertSame(['a.jpg', 'b.jpg'], $event->files);
    }

    public function testAFileBothOnDiskAndOffloadedIsListedTwiceBecauseTheGalleryDeduplicates(): void
    {
        $event = $this->collect($this->images(['assets/trip/a.jpg']), 'assets/trip', ['a.jpg']);

        self::assertSame(['a.jpg', 'a.jpg'], $event->files);
    }

    public function testKeysAreContentPathsSoTheObjectKeyPrefixSettingDoesNotAffectMatching(): void
    {
        $images = $this->images(['assets/trip/a.jpg'], [], 'assets/trip');

        self::assertSame(['a.jpg'], $this->collect($images, 'assets/trip')->files);
        self::assertSame([], $this->collect($images, 'assets/trip/assets/trip')->files);
    }

    public function testAnEmptyManifestAddsNothing(): void
    {
        $event = $this->collect($this->images([]), 'assets/trip', ['a.jpg']);

        self::assertSame(['a.jpg'], $event->files);
    }

    public function testAnEmptyGalleryPathAddsNothing(): void
    {
        $event = $this->collect($this->images(['a.jpg', 'x/b.jpg']), '');

        self::assertSame([], $event->files);
    }

    public function testAGalleryPathWithNoMatchingKeysAddsNothing(): void
    {
        $event = $this->collect($this->images(['assets/other/a.jpg']), 'assets/trip');

        self::assertSame([], $event->files);
    }
}
