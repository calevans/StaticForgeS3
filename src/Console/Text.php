<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Console;

use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Bucket listings and manifests are untrusted: keep control characters and console markup out of terminal output.
 */
final class Text
{
    /**
     * Replaces C0 and C1 controls and the bidi override/isolate characters, which can rewrite what a terminal shows.
     */
    public static function plain(string $value): string
    {
        return preg_replace('/[\x00-\x1f\x7f\x{80}-\x{9f}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '?', $value)
            // Not UTF-8: nothing outside printable ASCII can be trusted.
            ?? preg_replace('/[^\x20-\x7e]/', '?', $value)
            ?? '';
    }

    public static function safe(string $value): string
    {
        return OutputFormatter::escape(self::plain($value));
    }
}
