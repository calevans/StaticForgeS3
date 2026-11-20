<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

use Calevans\StaticForgeS3\Config\BucketConfig;
use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Manifest\MediaManifest;

/**
 * A valid configuration and a usable, location-matched manifest.
 */
final readonly class ReadySetup
{
    public function __construct(
        public OffloadConfig $offload,
        public BucketConfig $bucket,
        public MediaManifest $manifest,
        public SourceTree $source,
    ) {
    }
}
