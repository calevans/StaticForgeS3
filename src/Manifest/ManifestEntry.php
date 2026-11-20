<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Manifest;

use Calevans\StaticForgeS3\Exceptions\OffloadException;

final readonly class ManifestEntry
{
    public const FALLBACK_TYPE = 'application/octet-stream';
    private const TYPE_PATTERN = '~^[a-z0-9.+-]+/[a-z0-9.+-]+$~iD';
    private const DURATION_PATTERN = '~^\d+(:\d{1,2}){0,2}$~D';

    public function __construct(
        public int $size,
        public string $sha256,
        public string $sourceSha256,
        public string $type,
        public ?string $duration = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(string $path, array $data): self
    {
        $size = $data['size'] ?? null;
        $type = $data['type'] ?? null;
        $duration = $data['duration'] ?? null;

        if (!is_int($size) || $size < 0) {
            throw self::invalid($path, 'size');
        }
        if (!is_string($type) || !self::isValidType($type)) {
            throw self::invalid($path, 'type');
        }
        if ($duration !== null && !self::isValidDuration($duration)) {
            throw self::invalid($path, 'duration');
        }

        return new self(
            $size,
            self::hash($path, $data, 'sha256'),
            self::hash($path, $data, 'source_sha256'),
            $type,
            $duration,
        );
    }

    public static function isValidType(string $type): bool
    {
        return preg_match(self::TYPE_PATTERN, $type) === 1;
    }

    /**
     * A type that is safe to serve from the bucket's origin: anything a browser would render as a document is
     * downgraded, so an uploaded file can never run as a page.
     */
    public static function servableType(string|false $detected): string
    {
        if ($detected === false || !self::isValidType($detected)) {
            return self::FALLBACK_TYPE;
        }

        $type = strtolower($detected);
        if (str_starts_with($type, 'text/') || preg_match('/html|xml|svg/', $type) === 1) {
            return self::FALLBACK_TYPE;
        }

        return $detected;
    }

    public static function isValidDuration(mixed $duration): bool
    {
        return is_string($duration) && preg_match(self::DURATION_PATTERN, $duration) === 1;
    }

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        $data = [
            'size' => $this->size,
            'sha256' => $this->sha256,
            'source_sha256' => $this->sourceSha256,
            'type' => $this->type,
        ];
        if ($this->duration !== null) {
            $data['duration'] = $this->duration;
        }

        return $data;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function hash(string $path, array $data, string $field): string
    {
        $value = $data[$field] ?? null;
        if (!is_string($value) || preg_match('/^[0-9a-f]{64}$/', $value) !== 1) {
            throw self::invalid($path, $field);
        }

        return $value;
    }

    private static function invalid(string $path, string $field): OffloadException
    {
        return new OffloadException("Manifest entry \"{$path}\" has an invalid \"{$field}\"");
    }
}
