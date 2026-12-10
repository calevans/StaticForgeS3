<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Build;

use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use EICC\StaticForge\Core\PathGuard;
use EICC\Utils\Log;

/**
 * Answers one question: what does site-relative path P render as? Returns the S3 URL, or null for "leave as is".
 * One instance serves one build; its memo is never invalidated.
 */
final class MediaResolver
{
    private readonly string $sourceDir;

    /** @var array<string, string|null> */
    private array $memo = [];

    public function __construct(
        string $sourceDir,
        private readonly MediaManifest $manifest,
        private readonly OffloadConfig $config,
        private readonly bool $isDeploy,
        private readonly BuildState $state,
        private readonly Log $log,
    ) {
        $this->sourceDir = rtrim($sourceDir, '/');
    }

    /**
     * Rows 2-7 of the resolution table (row 1, an unusable manifest, means no resolver is built at all).
     */
    public function resolve(string $path): ?string
    {
        if (array_key_exists($path, $this->memo)) {
            return $this->memo[$path];
        }

        return $this->memo[$path] = MediaManifest::isValidKey($path) ? $this->resolveUncached($path) : null;
    }

    /**
     * Like resolve(), but a path that is neither in the manifest nor in the source tree is left alone without being
     * recorded or reported: the late pass sees files other features generate into the output (ResponsiveImages
     * variants), which are not media this feature owns. The memo is not written for those, so a normal pass that
     * meets the same path still reports it.
     */
    public function resolveQuietly(string $path): ?string
    {
        if (array_key_exists($path, $this->memo)) {
            return $this->memo[$path];
        }
        if (!MediaManifest::isValidKey($path)) {
            return null;
        }
        if (!$this->manifest->has($path) && (!$this->config->isDesignated($path) || !$this->sourceExists($path))) {
            return null;
        }

        return $this->resolve($path);
    }

    /**
     * Rows 2-3 only: files already in the manifest whose source is gone (or any manifest file in a deploy).
     * Records nothing in BuildState.
     */
    public function resolveEvicted(string $path): ?string
    {
        return MediaManifest::isValidKey($path) ? $this->resolveManifested($path) : null;
    }

    private function resolveUncached(string $path): ?string
    {
        if ($this->manifest->has($path)) {
            return $this->resolveManifested($path);
        }

        if (!$this->config->isDesignated($path)) {
            return null;
        }

        if ($this->sourceExists($path)) {
            if (!$this->isDeploy) {
                return null;
            }
            $this->state->markPromised($path);

            return $this->config->urlFor($path);
        }

        $this->state->markUnresolved($path);
        if (!$this->isDeploy) {
            $this->log->log('WARNING', "S3MediaOffload: {$path} is not in s3-media.json and not in the source tree");
        }

        return null;
    }

    private function resolveManifested(string $path): ?string
    {
        if (!$this->manifest->has($path)) {
            return null;
        }

        return $this->isDeploy || !$this->sourceExists($path) ? $this->config->urlFor($path) : null;
    }

    private function sourceExists(string $path): bool
    {
        return is_file(PathGuard::resolveInside($this->sourceDir . '/' . $path, $this->sourceDir));
    }
}
