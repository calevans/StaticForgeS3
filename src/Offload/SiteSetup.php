<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

use Calevans\StaticForgeS3\Config\BucketConfig;
use Calevans\StaticForgeS3\Config\ConfigFactory;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Manifest\ManifestLock;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Storage\ObjectStore;
use Calevans\StaticForgeS3\Storage\S3ObjectStore;
use EICC\Utils\Container;
use EICC\Utils\Log;

/**
 * Resolves configuration, manifest and object store from the container, shared by Feature and the commands.
 * Nothing is read until asked: commands are constructed on every CLI call.
 */
final class SiteSetup
{
    /**
     * @param ObjectStore|null $store replaces the lazily built S3 store
     */
    public function __construct(
        private readonly Container $container,
        private ?ObjectStore $store = null,
    ) {
    }

    /**
     * @return ReadySetup|null null when unconfigured (no s3_offload block and no manifest)
     * @throws OffloadException when configuration or manifest is unusable
     */
    public function resolve(): ?ReadySetup
    {
        $siteConfig = $this->container->getVariable('site_config');
        $factory = new ConfigFactory();
        $block = $factory->block(is_array($siteConfig) ? $siteConfig : []);
        $manifestFile = $this->variable('app_root') . '/' . MediaManifest::FILENAME;

        if ($block === null) {
            if (!file_exists($manifestFile)) {
                return null;
            }

            throw new OffloadException(MediaManifest::FILENAME . ' exists but siteconfig has no s3_offload block');
        }

        $bucket = $factory->bucket($_ENV);
        $offload = $factory->offload($block, $bucket);
        $manifest = MediaManifest::load($manifestFile, ManifestLocation::fromConfig($bucket, $offload));

        return new ReadySetup($offload, $bucket, $manifest, new SourceTree($this->variable('SOURCE_DIR'), $offload));
    }

    /**
     * @throws OffloadException with a one-line explanation when the command cannot proceed
     */
    public function require(): ReadySetup
    {
        return $this->resolve() ?? throw new OffloadException(
            'S3 media offload is not configured: add an s3_offload block to the site configuration'
        );
    }

    /**
     * Runs $callback holding the manifest lock; call it before resolve() when the run will save the manifest.
     *
     * @template T
     * @param \Closure(): T $callback
     * @return T
     * @throws OffloadException when another media operation holds the lock
     */
    public function locked(\Closure $callback): mixed
    {
        return ManifestLock::run($this->variable('app_root') . '/' . MediaManifest::FILENAME, $callback);
    }

    public function store(BucketConfig $bucket): ObjectStore
    {
        return $this->store ??= S3ObjectStore::fromConfig($bucket);
    }

    public function offloader(ReadySetup $ready, Log $log): MediaOffloader
    {
        return new MediaOffloader($this->store($ready->bucket), $ready->offload, $ready->source, $log);
    }

    public function variable(string $name): string
    {
        $value = $this->container->getVariable($name);
        if (!is_string($value) || $value === '') {
            throw new OffloadException("{$name} is not set in the container");
        }

        return rtrim($value, '/\\');
    }
}
