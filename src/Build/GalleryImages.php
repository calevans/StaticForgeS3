<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Build;

use Calevans\Gallery\Events\CollectImagesEvent;
use Calevans\StaticForgeS3\Manifest\MediaManifest;

/**
 * The S3 side of the gallery package's GALLERY_COLLECT_IMAGES event: offloaded images no longer exist on disk,
 * so the gallery's directory scan cannot find them.
 */
final readonly class GalleryImages
{
    public function __construct(private MediaManifest $manifest)
    {
    }

    /**
     * Not filtered by extension: the manifest decides what is offloaded, and the gallery applies its own image filter.
     */
    public function addOffloaded(CollectImagesEvent $event): void
    {
        // The gallery refuses an empty path; never hand it the whole manifest.
        if ($event->galleryPath === '') {
            return;
        }
        $prefix = $event->galleryPath . '/';

        foreach (array_keys($this->manifest->objects()) as $key) {
            $key = (string) $key;
            if (str_starts_with($key, $prefix)) {
                $event->files[] = substr($key, strlen($prefix));
            }
        }
    }
}
