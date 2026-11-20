<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Manifest;

use Calevans\StaticForgeS3\Exceptions\OffloadException;

/**
 * An exclusive advisory lock beside the manifest, held for any run that loads the manifest and saves it again,
 * so two runs cannot overwrite each other's entries. The lock file itself is left in place on purpose: removing
 * it would let a second process lock a different inode.
 */
final class ManifestLock
{
    public const SUFFIX = '.lock';

    /**
     * @template T
     * @param \Closure(): T $callback
     * @return T
     * @throws OffloadException when another process holds the lock or it cannot be taken
     */
    public static function run(string $manifestFile, \Closure $callback): mixed
    {
        $lockFile = $manifestFile . self::SUFFIX;
        $name = basename($lockFile);
        if (is_link($lockFile)) {
            throw new OffloadException("Refusing to use the lock file {$name}: it is a symbolic link");
        }
        // Checked before fopen() because opening a FIFO for writing blocks until a reader appears.
        if (file_exists($lockFile) && !is_file($lockFile)) {
            throw new OffloadException("Refusing to use the lock file {$name}: it is not a regular file");
        }

        $handle = @fopen($lockFile, 'c');
        if ($handle === false) {
            throw new OffloadException("Cannot open the lock file {$name}");
        }

        try {
            // Closes the window between the checks above and the open.
            $stat = fstat($handle);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                throw new OffloadException("Refusing to use the lock file {$name}: it is not a regular file");
            }

            $wouldBlock = 0;
            if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                throw new OffloadException($wouldBlock === 1
                    ? 'Another media operation is running; wait for it to finish'
                    : 'This filesystem does not support file locks, so media operations cannot be serialised here');
            }

            return $callback();
        } finally {
            fclose($handle);
        }
    }
}
