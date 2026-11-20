<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Manifest;

use Calevans\StaticForgeS3\Config\BucketConfig;
use Calevans\StaticForgeS3\Config\OffloadConfig;

final readonly class ManifestLocation
{
    public function __construct(
        public string $bucket,
        public ?string $endpoint,
        public string $prefix,
    ) {
    }

    public static function fromConfig(BucketConfig $bucket, OffloadConfig $offload): self
    {
        return new self($bucket->bucket, $bucket->endpoint, $offload->prefix);
    }

    public function equals(self $other): bool
    {
        return $this->bucket === $other->bucket
            && $this->endpoint === $other->endpoint
            && $this->prefix === $other->prefix;
    }

    public function describe(): string
    {
        return sprintf(
            'bucket "%s", endpoint "%s", prefix "%s"',
            $this->bucket,
            $this->endpoint ?? '',
            $this->prefix,
        );
    }
}
