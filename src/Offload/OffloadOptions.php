<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

final readonly class OffloadOptions
{
    /**
     * @param bool $keep leave local sources in place after a verified upload
     * @param list<string> $replace paths whose S3 copy may be overwritten by a changed source
     */
    public function __construct(
        public bool $keep = false,
        public array $replace = [],
    ) {
    }
}
