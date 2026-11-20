<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Build;

use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Offload\SourceTree;
use EICC\StaticForge\Core\Events\RenderEvent;

/**
 * The frontmatter half of the integration with the podcast package (PRE_RENDER 40 and 60).
 */
final class PodcastFrontmatter
{
    private const KINDS = ['audio', 'video'];

    /** Keys the podcast package treats as source-relative paths rather than URLs. */
    private const PATH_KEYS = ['audio_file', 'video_file', 'audio_url', 'video_url'];

    public function __construct(
        private readonly ReferenceRewriter $rewriter,
        private readonly MediaManifest $manifest,
        private readonly SourceTree $source,
        private readonly BuildState $state,
    ) {
    }

    /**
     * Before the podcast package: point evicted files at S3 and supply the size, type and duration it would
     * otherwise have inspected locally, so it takes its remote-URL path.
     */
    public function fillEvicted(RenderEvent $event): void
    {
        foreach (self::KINDS as $kind) {
            $value = $event->metadata["{$kind}_file"] ?? null;
            if (!is_string($value)) {
                continue;
            }

            $url = $this->rewriter->rewriteEvictedPath($value);
            $entry = $this->manifest->get(ltrim($value, '/'));
            if ($url === $value || $entry === null) {
                continue;
            }

            $event->metadata["{$kind}_file"] = $url;
            $this->fillMissing($event, "{$kind}_size", $entry->size);
            $this->fillMissing($event, "{$kind}_type", $entry->type);
            if ($entry->duration !== null) {
                $this->fillMissing($event, 'itunes_duration', $entry->duration);
            }
        }
    }

    /**
     * After the podcast package: rewrite what it produced and everything else, then record which local files it
     * tagged so the offloader accepts their output differing from the source.
     */
    public function rewriteAndCapture(RenderEvent $event): void
    {
        $this->capture($event);

        $event->metadata = $this->rewriter->rewriteMetadata($event->metadata, self::PATH_KEYS);

        foreach (['audio_url', 'video_url'] as $key) {
            $value = $event->metadata[$key] ?? null;
            if (is_string($value)) {
                $event->metadata[$key] = $this->rewriter->rewriteMediaPath($value);
            }
        }
    }

    /**
     * A file counts as tagged only when the podcast package demonstrably handled it: it reads audio_file before
     * video_file, but writes video_url whenever video_file is set at all. Afterwards that URL is this very path
     * and media_length is the size it measured.
     * That length is what the offloader holds the build output to.
     */
    private function capture(RenderEvent $event): void
    {
        $metadata = $event->metadata;
        $value = $metadata['audio_file'] ?? $metadata['video_file'] ?? null;
        $kind = isset($metadata['video_file']) ? 'video' : 'audio';
        $length = $metadata['media_length'] ?? null;
        if (!is_string($value) || !is_int($length)) {
            return;
        }

        $path = ltrim($value, '/');
        // The podcast package percent-encodes each segment of the URL path it generates.
        $expectedUrl = '/' . implode('/', array_map(rawurlencode(...), explode('/', $path)));
        if (!$this->source->isOffloadable($path) || ($metadata["{$kind}_url"] ?? null) !== $expectedUrl) {
            return;
        }

        $this->state->markTagged($path, $length);
        $duration = $metadata['itunes_duration'] ?? null;
        if (is_int($duration) || is_string($duration)) {
            $duration = (string) $duration;
            if (ManifestEntry::isValidDuration($duration)) {
                $this->state->recordDuration($path, $duration);
            }
        }
    }

    private function fillMissing(RenderEvent $event, string $key, int|string $value): void
    {
        if (!isset($event->metadata[$key])) {
            $event->metadata[$key] = $value;
        }
    }
}
