<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Config;

use Calevans\StaticForgeS3\Manifest\MediaManifest;

final readonly class OffloadConfig
{
    /** Host, optional port and path of a URL that ends up in rewritten pages: plain characters only. */
    public const HOST_AND_PATH_PATTERN = '[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~!$&*+,;=:@%/-]*)?';
    private const PUBLIC_URL_PATTERN = '#^https://' . self::HOST_AND_PATH_PATTERN . '$#iD';

    /**
     * @param list<string> $extensions lowercase, no leading dot
     * @param string $publicUrl resolved base URL without trailing slash
     * @param string $prefix key prefix without leading or trailing slash, empty for none
     */
    public function __construct(
        public array $extensions,
        public string $publicUrl,
        public string $prefix,
        public ?string $acl,
    ) {
    }

    public static function isValidPublicUrl(string $url): bool
    {
        return preg_match(self::PUBLIC_URL_PATTERN, $url) === 1;
    }

    public static function isValidPrefix(string $prefix): bool
    {
        return $prefix === '' || MediaManifest::isValidKey($prefix);
    }

    public function isDesignated(string $path): bool
    {
        // pathinfo() reads a dotfile such as ".mp3" as having extension "mp3"; a hidden file is not media.
        if (str_starts_with(basename($path), '.')) {
            return false;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $extension !== '' && in_array($extension, $this->extensions, true);
    }

    public function keyFor(string $path): string
    {
        return $this->prefix === '' ? $path : $this->prefix . '/' . $path;
    }

    public function urlFor(string $path): string
    {
        $segments = array_map(rawurlencode(...), explode('/', $this->keyFor($path)));

        return $this->publicUrl . '/' . implode('/', $segments);
    }
}
