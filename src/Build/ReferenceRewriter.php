<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Build;

use Calevans\StaticForgeS3\Exceptions\OffloadException;

final class ReferenceRewriter
{
    /**
     * Stops at whitespace, quote, bracket, comma (srcset), ampersand (HTML entity), query and fragment.
     */
    private const PATH_CHARS = '[^\s"\'<>()\\\\?#,&]+';

    private readonly string $htmlPattern;
    private readonly string $valuePattern;

    /**
     * @param list<string> $baseUrls every URL the site may be served under (container and canonical env)
     */
    public function __construct(
        private readonly MediaResolver $resolver,
        array $baseUrls,
        private readonly string $publicUrl,
    ) {
        $alternatives = self::alternatives($baseUrls);
        $this->htmlPattern = '~(?|' . $alternatives . ')~';
        $this->valuePattern = '~\A(?|' . $alternatives . ')([?#].*)?\z~s';
    }

    /**
     * URL mode over a whole document or fragment. Untouched bytes stay untouched.
     *
     * @param bool $quiet leave unknown paths alone without recording or reporting them (see resolveQuietly)
     */
    public function rewriteHtml(string $html, bool $quiet = false): string
    {
        $result = preg_replace_callback(
            $this->htmlPattern,
            function (array $m) use ($quiet): string {
                if ($this->isPublicUrl($m[0])) {
                    return $m[0];
                }
                $path = rawurldecode($m[1]);

                return ($quiet ? $this->resolver->resolveQuietly($path) : $this->resolver->resolve($path)) ?? $m[0];
            },
            $html,
        );

        if ($result === null) {
            throw new OffloadException('Reference rewriting failed: ' . preg_last_error_msg());
        }

        return $result;
    }

    /**
     * URL mode over metadata: only whole-string values are rewritten, nested arrays are walked.
     *
     * @template K of array-key
     * @param array<K, mixed> $metadata
     * @param list<string> $skip top-level keys to leave alone (path-mode values)
     * @return array<K, mixed>
     */
    public function rewriteMetadata(array $metadata, array $skip): array
    {
        foreach ($metadata as $key => $value) {
            if (in_array($key, $skip, true)) {
                continue;
            }
            $metadata[$key] = $this->rewriteValue($value);
        }

        return $metadata;
    }

    /**
     * Path mode, all resolution rows.
     */
    public function rewriteMediaPath(string $value): string
    {
        $path = $this->pathFromValue($value);

        return $path === null ? $value : ($this->resolver->resolve($path) ?? $value);
    }

    /**
     * Path mode, rows 1-2 only.
     */
    public function rewriteEvictedPath(string $value): string
    {
        $path = $this->pathFromValue($value);

        return $path === null ? $value : ($this->resolver->resolveEvicted($path) ?? $value);
    }

    private function pathFromValue(string $value): ?string
    {
        if (preg_match('~^https?://~i', $value) === 1) {
            return null;
        }

        $path = ltrim($value, '/');

        return $path === '' ? null : $path;
    }

    private function rewriteValue(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->rewriteValue($item);
            }

            return $value;
        }

        if (!is_string($value) || $this->isPublicUrl($value) || preg_match($this->valuePattern, $value, $m) !== 1) {
            return $value;
        }

        $url = $this->resolver->resolve(rawurldecode($m[1]));

        return $url === null ? $value : $url . ($m[2] ?? '');
    }

    /**
     * A public_url on the site's own host would otherwise be read back as a site path on the second
     * pass (MARKDOWN_CONVERTED, then POST_RENDER) and reported as unresolved media.
     */
    private function isPublicUrl(string $url): bool
    {
        return stripos($url, $this->publicUrl . '/') === 0;
    }

    /**
     * Every alternative captures the path in group 1 (branch reset). Longer base paths come first so
     * "/sub/assets/x.mp3" is not read as the root-relative path "sub/assets/x.mp3" of a base without a path.
     *
     * @param list<string> $baseUrls
     */
    private static function alternatives(array $baseUrls): string
    {
        /** @var array<string, array{origin: string, prefix: string}> $bases */
        $bases = [];
        foreach ($baseUrls as $url) {
            $parts = parse_url($url);
            if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
                continue;
            }
            $host = $parts['host'] ?? '';
            if ($host === '') {
                continue;
            }
            $origin = $parts['scheme'] . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $prefix = rtrim($parts['path'] ?? '', '/');
            $bases[$origin . $prefix] = ['origin' => $origin, 'prefix' => $prefix];
        }

        $prefixes = array_unique(array_column($bases, 'prefix'));
        if ($prefixes === []) {
            $prefixes = [''];
        }
        usort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        usort($bases, static fn (array $a, array $b): int => strlen($b['prefix']) <=> strlen($a['prefix']));

        $path = '(' . self::PATH_CHARS . ')';
        $alternatives = [];
        foreach ($bases as $base) {
            $alternatives[] = '(?<![A-Za-z0-9+.-])(?i:' . preg_quote($base['origin'], '~') . ')'
                . preg_quote($base['prefix'], '~') . '/' . $path;
        }
        foreach ($prefixes as $prefix) {
            $alternatives[] = '(?<![\w.\~%:/@+-])' . preg_quote($prefix, '~') . '/' . $path;
        }

        return implode('|', $alternatives);
    }
}
