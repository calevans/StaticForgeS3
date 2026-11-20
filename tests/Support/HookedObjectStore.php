<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Support;

use Calevans\StaticForgeS3\Storage\ObjectStore;

/**
 * Wraps an InMemoryObjectStore and lets a test run code, or throw, at the moment a put or HEAD happens.
 */
final class HookedObjectStore implements ObjectStore
{
    /** @var (\Closure(string): void)|null */
    public ?\Closure $beforePut = null;

    /** @var (\Closure(string): void)|null */
    public ?\Closure $beforeHead = null;

    /** @var (\Closure(string, string): void)|null receives the key and the destination file */
    public ?\Closure $beforeDownload = null;

    public function __construct(public readonly InMemoryObjectStore $inner)
    {
    }

    public function put(string $key, string $localFile, string $contentType, ?string $acl): void
    {
        if ($this->beforePut !== null) {
            ($this->beforePut)($key);
        }
        $this->inner->put($key, $localFile, $contentType, $acl);
    }

    public function headSize(string $key): ?int
    {
        if ($this->beforeHead !== null) {
            ($this->beforeHead)($key);
        }

        return $this->inner->headSize($key);
    }

    public function download(string $key, string $destinationFile): void
    {
        if ($this->beforeDownload !== null) {
            ($this->beforeDownload)($key, $destinationFile);
        }
        $this->inner->download($key, $destinationFile);
    }

    public function list(string $prefix): iterable
    {
        return $this->inner->list($prefix);
    }

    public function delete(array $keys): array
    {
        return $this->inner->delete($keys);
    }
}
