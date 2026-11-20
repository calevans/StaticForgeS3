<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

interface SiteRenderer
{
    /**
     * Renders the site once and hands the build root to $use; the build is discarded when it returns.
     *
     * @template T
     * @param \Closure(string): T $use
     * @return T
     * @throws \Calevans\StaticForgeS3\Exceptions\OffloadException when the render fails
     */
    public function render(\Closure $use): mixed;
}
