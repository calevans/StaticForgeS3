<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use EICC\StaticForge\Core\Application;
use EICC\StaticForge\Core\ErrorHandler;
use EICC\Utils\Container;

/**
 * Renders the site once into a private temp directory. Core cannot render twice in one process, so this
 * runs at most once per process and never retries.
 */
final class TempSiteRender implements SiteRenderer
{
    public function __construct(private readonly Container $container)
    {
    }

    /**
     * @template T
     * @param \Closure(string): T $use receives the build root; the directory is removed when it returns
     * @return T
     */
    public function render(\Closure $use): mixed
    {
        $original = $this->container->getVariable('OUTPUT_DIR');
        if (!is_string($original) || $original === '') {
            throw new OffloadException('OUTPUT_DIR is not set in the container');
        }

        $tmp = $this->container->getVariable('TMP_DIR');
        $base = is_string($tmp) && $tmp !== '' ? rtrim($tmp, '/') : sys_get_temp_dir();
        $dir = $base . '/staticforge_s3_' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new OffloadException("Cannot create temporary directory {$dir}");
        }

        $this->container->updateVariable('OUTPUT_DIR', $dir);

        try {
            if (!(new Application($this->container))->generate()) {
                throw new OffloadException('Site generation failed; check the logs');
            }

            $failed = $this->container->get(ErrorHandler::class)->getErrorStats()['files_failed'];
            if ($failed !== []) {
                throw new OffloadException(sprintf('%d file(s) failed to render: %s', count($failed), $failed[0]));
            }

            return $use($dir);
        } finally {
            $this->container->updateVariable('OUTPUT_DIR', $original);
            $this->remove($dir);
        }
    }

    private function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($dir);
    }
}
