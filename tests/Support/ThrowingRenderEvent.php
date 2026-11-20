<?php

declare(strict_types=1);

// phpcs:ignoreFile -- PHP 8.4 property hooks are not understood by the installed PHP_CodeSniffer.

namespace Calevans\StaticForgeS3\Tests\Support;

use EICC\StaticForge\Core\Events\RenderEvent;

/**
 * A RenderEvent whose payload throws when read once armed, to drive a listener's catch-and-log path.
 */
final class ThrowingRenderEvent extends RenderEvent
{
    public bool $armed = false;

    /** @var array<string, mixed> */
    public array $metadata {
        get {
            if ($this->armed) {
                throw new \RuntimeException('metadata exploded');
            }

            return $this->metadata;
        }
        set => $this->metadata = $value;
    }

    public ?string $renderedContent {
        get {
            if ($this->armed) {
                throw new \RuntimeException('content exploded');
            }

            return $this->renderedContent;
        }
        set => $this->renderedContent = $value;
    }
}
