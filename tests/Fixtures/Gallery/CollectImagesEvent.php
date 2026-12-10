<?php

declare(strict_types=1);

namespace Calevans\Gallery\Events;

use EICC\StaticForge\Core\Events\Event;

/**
 * Same FQCN and contract as the staticforge-gallery class, which is not a dependency of this package.
 * Loaded by tests/bootstrap.php only.
 */
class CollectImagesEvent extends Event
{
    public const NAME = 'GALLERY_COLLECT_IMAGES';

    /**
     * @param list<string> $files
     */
    public function __construct(public readonly string $galleryPath, public array $files)
    {
        parent::__construct(self::NAME);
    }
}
