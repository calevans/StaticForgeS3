<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Filesystem;

use Calevans\StaticForgeS3\Exceptions\OffloadException;

/**
 * Files that appear complete or not at all: staged next to the destination so the final step stays on one
 * filesystem, and flushed to disk before they are put in place.
 */
final class AtomicFile
{
    public const DOWNLOAD_PREFIX = '.s3-download-';
    public const MANIFEST_PREFIX = '.s3-media-';

    public static function write(string $destination, string $contents, string $tempPrefix): void
    {
        $temp = self::tempIn(dirname($destination), $tempPrefix);

        try {
            $handle = fopen($temp, 'wb');
            if ($handle === false) {
                throw new OffloadException('Cannot open the temporary file next to ' . basename($destination));
            }
            try {
                $written = fwrite($handle, $contents) === strlen($contents) && fflush($handle) && fsync($handle);
            } finally {
                fclose($handle);
            }
            if (!$written || !chmod($temp, 0644)) {
                throw new OffloadException('Cannot write the temporary file for ' . basename($destination));
            }
            if (!@rename($temp, $destination)) {
                throw new OffloadException('Cannot replace ' . basename($destination));
            }
        } catch (\Throwable $e) {
            self::discard($temp);
            throw $e;
        }
    }

    /**
     * @throws OffloadException when the file could not be created in $directory itself; tempnam() silently falls
     *                          back to the system temp directory, which would turn the final rename into a copy
     */
    public static function tempIn(string $directory, string $prefix): string
    {
        $temp = @tempnam($directory, $prefix);
        if ($temp === false) {
            throw new OffloadException('Cannot create a temporary file in ' . $directory);
        }

        if (realpath(dirname($temp)) !== realpath($directory)) {
            self::discard($temp);
            throw new OffloadException('Cannot create a temporary file in ' . $directory);
        }

        return $temp;
    }

    public static function flush(string $file): void
    {
        $handle = fopen($file, 'r+b');
        if ($handle === false) {
            throw new OffloadException('Cannot open ' . basename($file) . ' to flush it to disk');
        }
        try {
            if (!fflush($handle) || !fsync($handle)) {
                throw new OffloadException('Cannot flush ' . basename($file) . ' to disk');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Moves a staged file into place. Without $overwrite the destination is not replaced, even by a file that
     * appeared after the caller last looked: link() fails when the name is taken, where rename() would not.
     *
     * @return bool false when the destination already exists and $overwrite is off (the staged file is removed)
     * @throws OffloadException
     */
    public static function publish(string $temp, string $destination, bool $overwrite): bool
    {
        if ($overwrite) {
            if (!@rename($temp, $destination)) {
                throw new OffloadException('Cannot move the file into place');
            }

            return true;
        }

        if (@link($temp, $destination)) {
            self::discard($temp);

            return true;
        }

        if (file_exists($destination) || is_link($destination)) {
            self::discard($temp);

            return false;
        }

        // No hard links on this filesystem (some network and FUSE mounts): accept the small race a rename leaves.
        if (!@rename($temp, $destination)) {
            throw new OffloadException('Cannot move the file into place');
        }

        return true;
    }

    /**
     * Staged files that a killed process never cleaned up. Symbolic links are neither followed nor listed.
     *
     * @return list<string> sorted absolute paths
     */
    public static function leftovers(string $directory, bool $recursive): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $directory = rtrim($directory, '/');
        $iterator = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS);
        $files = $recursive
            ? new \RecursiveIteratorIterator(
                $iterator,
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD,
            )
            : $iterator;

        $found = [];
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }

            $name = $file->getFilename();
            if (str_starts_with($name, self::DOWNLOAD_PREFIX) || str_starts_with($name, self::MANIFEST_PREFIX)) {
                $found[] = $file->getPathname();
            }
        }

        sort($found, SORT_STRING);

        return $found;
    }

    public static function discard(string $temp): void
    {
        if (file_exists($temp)) {
            unlink($temp);
        }
    }
}
