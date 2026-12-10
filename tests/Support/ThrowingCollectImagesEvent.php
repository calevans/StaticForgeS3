<?php

declare(strict_types=1);

// phpcs:ignoreFile -- PHP 8.4 property hooks are not understood by the installed PHP_CodeSniffer.

namespace Calevans\StaticForgeS3\Tests\Support;

use Calevans\Gallery\Events\CollectImagesEvent;
use RuntimeException;

/**
 * Once armed, reading the files list throws, standing in for a listing that fails mid-run.
 */
final class ThrowingCollectImagesEvent extends CollectImagesEvent
{
    public bool $armed = false;

    /** @var list<string> */
    public array $files {
        &get {
            if ($this->armed) {
                throw new RuntimeException('listing failed');
            }

            return $this->files;
        }
    }
}
