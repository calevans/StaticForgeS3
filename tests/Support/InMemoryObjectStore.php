<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Support;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Storage\ObjectStore;

final class InMemoryObjectStore implements ObjectStore
{
    /** @var array<string, array{body: string, type: string, acl: ?string}> */
    private array $objects = [];

    /** @var array<string, string> */
    private array $failures = [];

    /** @var array<string, string> */
    private array $deleteFailures = [];

    /** @var list<string> */
    private array $calls = [];

    public function seed(string $key, string $body, string $type = 'application/octet-stream'): void
    {
        $this->objects[$key] = ['body' => $body, 'type' => $type, 'acl' => null];
    }

    public function has(string $key): bool
    {
        return isset($this->objects[$key]);
    }

    public function body(string $key): ?string
    {
        return $this->objects[$key]['body'] ?? null;
    }

    public function contentType(string $key): ?string
    {
        return $this->objects[$key]['type'] ?? null;
    }

    public function acl(string $key): ?string
    {
        return $this->objects[$key]['acl'] ?? null;
    }

    /** @return list<string> */
    public function keys(): array
    {
        $keys = array_map(strval(...), array_keys($this->objects));
        sort($keys, SORT_STRING);

        return $keys;
    }

    /** @return list<string> Calls made, as "method:key" (delete is "delete:key" per key). */
    public function calls(): array
    {
        return $this->calls;
    }

    /** Make every later call to $method (put, headSize, download, list, delete) throw. */
    public function failOn(string $method, string $message = 'injected failure'): void
    {
        $this->failures[$method] = $message;
    }

    public function failDeleteOf(string $key, string $reason = 'AccessDenied'): void
    {
        $this->deleteFailures[$key] = $reason;
    }

    public function put(string $key, string $localFile, string $contentType, ?string $acl): void
    {
        $this->calls[] = 'put:' . $key;
        $this->maybeFail('put');

        $body = is_file($localFile) ? file_get_contents($localFile) : false;
        if ($body === false) {
            throw new OffloadException(sprintf('Cannot read "%s".', $localFile));
        }

        $this->objects[$key] = ['body' => $body, 'type' => $contentType, 'acl' => $acl];
    }

    public function headSize(string $key): ?int
    {
        $this->calls[] = 'headSize:' . $key;
        $this->maybeFail('headSize');

        return isset($this->objects[$key]) ? strlen($this->objects[$key]['body']) : null;
    }

    public function download(string $key, string $destinationFile): void
    {
        $this->calls[] = 'download:' . $key;
        $this->maybeFail('download');

        if (!isset($this->objects[$key])) {
            throw new OffloadException(sprintf('Download of "%s" failed: NoSuchKey', $key));
        }
        if (file_put_contents($destinationFile, $this->objects[$key]['body']) === false) {
            throw new OffloadException(sprintf('Cannot write "%s".', $destinationFile));
        }
    }

    public function list(string $prefix): iterable
    {
        $this->calls[] = 'list:' . $prefix;
        $this->maybeFail('list');

        foreach ($this->keys() as $key) {
            if (str_starts_with($key, $prefix)) {
                yield $key => strlen($this->objects[$key]['body']);
            }
        }
    }

    public function delete(array $keys): array
    {
        $failed = [];
        if (isset($this->failures['delete'])) {
            foreach ($keys as $key) {
                $failed[$key] = $this->failures['delete'];
            }

            return $failed;
        }

        foreach ($keys as $key) {
            $this->calls[] = 'delete:' . $key;
            if (isset($this->deleteFailures[$key])) {
                $failed[$key] = $this->deleteFailures[$key];
                continue;
            }
            unset($this->objects[$key]);
        }

        return $failed;
    }

    private function maybeFail(string $method): void
    {
        if (isset($this->failures[$method])) {
            throw new OffloadException($this->failures[$method]);
        }
    }
}
