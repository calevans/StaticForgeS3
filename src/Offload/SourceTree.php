<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Manifest\MediaManifest;

/**
 * Which files are offloadable. Symlinks are never offloadable, and neither is a file reached through a symlinked
 * directory, so a link cannot point an upload or a delete at a file outside the tree.
 */
final readonly class SourceTree
{
    private string $root;

    public function __construct(string $sourceDir, private OffloadConfig $config)
    {
        $this->root = rtrim($sourceDir, '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    public function pathFor(string $path): string
    {
        return $this->root . '/' . $path;
    }

    public function isOffloadable(string $path): bool
    {
        if (!$this->config->isDesignated($path) || !MediaManifest::isValidKey($path)) {
            return false;
        }

        $file = $this->pathFor($path);

        return is_file($file) && !is_link($file) && $this->contains($file);
    }

    /**
     * Whether an existing path really lives inside the source directory once every symlink is resolved. The root
     * itself may be a symlink: both sides are resolved before they are compared.
     */
    public function contains(string $existingPath): bool
    {
        $realRoot = realpath($this->root);
        $real = realpath($existingPath);

        return $realRoot !== false
            && $real !== false
            && ($real === $realRoot || str_starts_with($real, $realRoot . DIRECTORY_SEPARATOR));
    }

    /**
     * Designated files in the build output that have a source file.
     *
     * @return list<string> sorted
     */
    public function offloadableIn(string $buildRoot): array
    {
        return array_values(array_filter($this->designatedFiles($buildRoot), $this->isOffloadable(...)));
    }

    /**
     * Every designated file under the source directory, whether or not the build published it.
     *
     * @return list<string> sorted
     */
    public function designatedSources(): array
    {
        return $this->designatedFiles($this->root);
    }

    /**
     * @return list<string> sorted
     */
    private function designatedFiles(string $root): array
    {
        $root = rtrim($root, '/');
        if (!is_dir($root)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }

            $path = strtr(substr($file->getPathname(), strlen($root) + 1), DIRECTORY_SEPARATOR, '/');
            if ($this->config->isDesignated($path) && MediaManifest::isValidKey($path)) {
                $files[] = $path;
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }
}
