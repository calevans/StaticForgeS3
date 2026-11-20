<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Manifest;

use Calevans\StaticForgeS3\Config\BucketConfig;
use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Filesystem\AtomicFile;

final class MediaManifest
{
    public const FILENAME = 's3-media.json';

    private const VERSION = 1;

    /**
     * @param array<string, ManifestEntry> $objects
     * @param array<string, true> $retired
     */
    private function __construct(
        private readonly string $file,
        private readonly ManifestLocation $location,
        private array $objects,
        private array $retired,
    ) {
    }

    /**
     * A missing file yields an empty manifest. A present but unreadable, malformed or foreign-location file throws.
     *
     * @throws OffloadException
     */
    public static function load(string $file, ManifestLocation $location): self
    {
        if (!file_exists($file)) {
            return new self($file, $location, [], []);
        }

        $json = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
        if ($json === false) {
            throw new OffloadException('Manifest ' . basename($file) . ' is not readable');
        }

        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new OffloadException('Manifest ' . basename($file) . ' is not valid JSON: ' . $e->getMessage());
        }

        if (!is_array($data) || ($data['version'] ?? null) !== self::VERSION) {
            throw new OffloadException('Manifest ' . basename($file) . ' has an unsupported or missing version');
        }

        $stored = self::parseLocation($data['location'] ?? null);
        if (!$stored->equals($location)) {
            throw new OffloadException(sprintf(
                '%s is for %s but the configuration is %s',
                basename($file),
                $stored->describe(),
                $location->describe(),
            ));
        }

        $objects = self::parseObjects($data['objects'] ?? null);
        $retired = self::parseRetired($data['retired'] ?? null);

        foreach (array_keys($retired) as $path) {
            if (isset($objects[$path])) {
                throw new OffloadException("Manifest path \"{$path}\" is in both objects and retired");
            }
        }

        return new self($file, $location, $objects, $retired);
    }

    public static function isValidKey(string $key): bool
    {
        if ($key === '' || str_starts_with($key, '/') || str_contains($key, '\\')) {
            return false;
        }
        // The //u match fails on invalid UTF-8, which would otherwise reach keys, URLs and file names.
        if (preg_match('/[\x00-\x1f\x7f]/', $key) === 1 || preg_match('//u', $key) !== 1) {
            return false;
        }
        foreach (explode('/', $key) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    public function has(string $path): bool
    {
        return isset($this->objects[$path]);
    }

    public function get(string $path): ?ManifestEntry
    {
        return $this->objects[$path] ?? null;
    }

    /**
     * @return array<string, ManifestEntry> sorted by path
     */
    public function objects(): array
    {
        $objects = $this->objects;
        ksort($objects, SORT_STRING);

        return $objects;
    }

    /**
     * @return list<string> sorted
     */
    public function retired(): array
    {
        $retired = array_map(strval(...), array_keys($this->retired));
        sort($retired, SORT_STRING);

        return $retired;
    }

    public function put(string $path, ManifestEntry $entry): void
    {
        $this->assertWritable($path);
        if (isset($this->retired[$path])) {
            throw new OffloadException("\"{$path}\" is listed in retired; remove it from retired to offload it again");
        }

        $this->objects[$path] = $entry;
    }

    public function retire(string $path): void
    {
        $this->assertWritable($path);
        if (!isset($this->objects[$path])) {
            throw new OffloadException("\"{$path}\" is not in the manifest objects");
        }

        unset($this->objects[$path]);
        $this->retired[$path] = true;
    }

    public function purgeRetired(string $path): void
    {
        $this->assertWritable($path);
        unset($this->retired[$path]);
    }

    public function save(): void
    {
        $objects = [];
        foreach ($this->objects() as $path => $entry) {
            $objects[$path] = $entry->toArray();
        }

        $json = json_encode(
            [
                'version' => self::VERSION,
                'location' => [
                    'bucket' => $this->location->bucket,
                    'endpoint' => $this->location->endpoint,
                    'prefix' => $this->location->prefix,
                ],
                'objects' => $objects === [] ? new \stdClass() : $objects,
                'retired' => $this->retired(),
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . "\n";

        AtomicFile::write($this->file, $json, AtomicFile::MANIFEST_PREFIX);
    }

    private function assertWritable(string $path): void
    {
        if (!self::isValidKey($path)) {
            throw new OffloadException('Invalid manifest key: ' . self::printable($path));
        }
    }

    private static function parseLocation(mixed $data): ManifestLocation
    {
        $endpoint = is_array($data) ? ($data['endpoint'] ?? null) : null;
        if (
            !is_array($data)
            || !is_string($data['bucket'] ?? null)
            || !is_string($data['prefix'] ?? null)
            || ($endpoint !== null && !is_string($endpoint))
        ) {
            throw new OffloadException('Manifest location is missing or malformed');
        }

        if (
            !BucketConfig::isValidName($data['bucket'])
            || !OffloadConfig::isValidPrefix($data['prefix'])
            || ($endpoint !== null && !BucketConfig::isValidEndpoint($endpoint))
        ) {
            throw new OffloadException('Manifest location holds a bucket, endpoint or prefix that is not valid');
        }

        return new ManifestLocation($data['bucket'], $endpoint, $data['prefix']);
    }

    /**
     * @return array<string, ManifestEntry>
     */
    private static function parseObjects(mixed $data): array
    {
        if (!is_array($data)) {
            throw new OffloadException('Manifest "objects" must be an object');
        }

        $objects = [];
        foreach ($data as $key => $value) {
            $path = (string) $key;
            if (!self::isValidKey($path)) {
                throw new OffloadException('Manifest contains an invalid key: ' . self::printable($path));
            }
            if (!is_array($value)) {
                throw new OffloadException("Manifest entry \"{$path}\" must be an object");
            }
            $objects[$path] = ManifestEntry::fromArray($path, $value);
        }

        return $objects;
    }

    /**
     * @return array<string, true>
     */
    private static function parseRetired(mixed $data): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new OffloadException('Manifest "retired" must be a list');
        }

        $retired = [];
        foreach ($data as $path) {
            if (!is_string($path) || !self::isValidKey($path)) {
                throw new OffloadException('Manifest "retired" contains an invalid key: ' . self::printable($path));
            }
            $retired[$path] = true;
        }

        return $retired;
    }

    private static function printable(mixed $value): string
    {
        return is_string($value) ? json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE) ?: '?' : get_debug_type($value);
    }
}
