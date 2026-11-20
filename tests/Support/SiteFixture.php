<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Support;

use Calevans\StaticForgeS3\Manifest\ManifestLock;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Offload\SiteSetup;
use Calevans\StaticForgeS3\Storage\ObjectStore;
use EICC\Utils\Container;

/**
 * A throwaway site on disk (app root, content dir, build dir) plus the container and store the commands use.
 * Configured for bucket "test-bucket", prefix "site", extension mp3.
 */
final class SiteFixture
{
    public readonly string $root;
    public readonly string $source;
    public readonly string $build;
    public readonly InMemoryObjectStore $store;
    public readonly SiteSetup $setup;
    private readonly Container $container;

    /** @var array<string, mixed> */
    private array $previousEnv = [];

    /**
     * @param array<string, mixed>|null $s3Config null leaves the site without an s3_offload block
     */
    public function __construct(?array $s3Config = ['extensions' => ['mp3'], 'prefix' => 'site'])
    {
        $this->root = sys_get_temp_dir() . '/sf3-cmd-' . bin2hex(random_bytes(6));
        $this->source = $this->root . '/content';
        $this->build = $this->root . '/public';
        mkdir($this->source, 0755, true);
        mkdir($this->build, 0755, true);

        foreach (['S3_BUCKET', 'S3_ENDPOINT', 'S3_ACCESS_KEY', 'S3_SECRET_KEY', 'S3_REGION'] as $name) {
            $this->previousEnv[$name] = $_ENV[$name] ?? null;
            unset($_ENV[$name]);
        }
        $_ENV['S3_BUCKET'] = 'test-bucket';

        $container = new Container();
        $container->setVariable('app_root', $this->root);
        $container->setVariable('SOURCE_DIR', $this->source);
        $container->setVariable('OUTPUT_DIR', $this->build);
        $container->setVariable('site_config', $s3Config === null ? [] : ['s3_offload' => $s3Config]);

        $this->container = $container;
        $this->store = new InMemoryObjectStore();
        $this->setup = new SiteSetup($container, $this->store);
    }

    public function setupWith(ObjectStore $store): SiteSetup
    {
        return new SiteSetup($this->container, $store);
    }

    /**
     * Takes the manifest lock the way another running media operation would. Release by closing the handle.
     *
     * @return resource
     */
    public function holdLock()
    {
        $handle = fopen($this->root . '/' . MediaManifest::FILENAME . ManifestLock::SUFFIX, 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('cannot take the test lock');
        }

        return $handle;
    }

    public function cleanup(): void
    {
        foreach ($this->previousEnv as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }
        $this->remove($this->root);
    }

    public function write(string $file, string $body): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $body);
    }

    /**
     * @param array<string, string> $objects path => body that the manifest describes
     * @param list<string> $retired
     */
    public function manifest(array $objects, array $retired = [], string $bucket = 'test-bucket'): void
    {
        $entries = [];
        foreach ($objects as $path => $body) {
            $hash = hash('sha256', $body);
            $entries[$path] = [
                'size' => strlen($body),
                'sha256' => $hash,
                'source_sha256' => $hash,
                'type' => 'audio/mpeg',
            ];
        }

        $this->rawManifest((string) json_encode([
            'version' => 1,
            'location' => ['bucket' => $bucket, 'endpoint' => null, 'prefix' => 'site'],
            'objects' => $entries === [] ? new \stdClass() : $entries,
            'retired' => $retired,
        ]));
    }

    public function rawManifest(string $json): void
    {
        file_put_contents($this->root . '/' . MediaManifest::FILENAME, $json);
    }

    public function manifestJson(): string
    {
        return (string) file_get_contents($this->root . '/' . MediaManifest::FILENAME);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $this->remove($path . '/' . $item);
            }
        }
        rmdir($path);
    }
}
