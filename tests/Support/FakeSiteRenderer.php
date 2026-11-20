<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Support;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Offload\SiteRenderer;

/**
 * Stands in for TempSiteRender: hands a prepared build root to the callback instead of running core.
 */
final class FakeSiteRenderer implements SiteRenderer
{
    public int $renders = 0;

    public function __construct(private readonly ?string $buildRoot, private readonly ?string $failure = null)
    {
    }

    public function render(\Closure $use): mixed
    {
        $this->renders++;
        if ($this->failure !== null || $this->buildRoot === null) {
            throw new OffloadException($this->failure ?? 'render failed');
        }

        return $use($this->buildRoot);
    }
}
