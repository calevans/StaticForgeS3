<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

final readonly class OffloadReport
{
    /**
     * @param list<string> $uploaded
     * @param list<string> $unchanged already in S3 with the same content
     * @param list<string> $deleted local sources removed after verification
     * @param array<string, string> $kept path => why the local source was left in place
     */
    public function __construct(
        public array $uploaded,
        public array $unchanged,
        public array $deleted,
        public array $kept,
    ) {
    }
}
