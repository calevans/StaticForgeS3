<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Build;

use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Build\MediaResolver;
use Calevans\StaticForgeS3\Build\PodcastFrontmatter;
use Calevans\StaticForgeS3\Build\ReferenceRewriter;
use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Offload\SourceTree;
use Calevans\StaticForgeS3\Tests\TestCase;
use EICC\StaticForge\Core\Events\RenderEvent;
use EICC\Utils\Log;

final class PodcastFrontmatterTest extends TestCase
{
    private const CDN = 'https://cdn.example.com';
    private const URL = self::CDN . '/site/assets/ep1.mp3';

    private string $root;
    private string $source;
    private BuildState $state;
    private MediaManifest $manifest;
    private OffloadConfig $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sf3-frontmatter-' . bin2hex(random_bytes(6));
        $this->source = $this->root . '/content';
        mkdir($this->source . '/assets', 0755, true);
        $this->state = new BuildState();
        $this->config = new OffloadConfig(['mp3', 'mp4'], self::CDN, 'site', null);
        $this->manifest = MediaManifest::load(
            $this->root . '/' . MediaManifest::FILENAME,
            new ManifestLocation('bucket', null, 'site'),
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->source . '/assets/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->source . '/assets');
        rmdir($this->source);
        rmdir($this->root);
    }

    private function entry(?string $duration = '12:34'): ManifestEntry
    {
        return new ManifestEntry(1234, str_repeat('a', 64), str_repeat('b', 64), 'audio/mpeg', $duration);
    }

    private function frontmatter(bool $deploy): PodcastFrontmatter
    {
        $rewriter = new ReferenceRewriter(
            new MediaResolver(
                $this->source,
                $this->manifest,
                $this->config,
                $deploy,
                $this->state,
                $this->createStub(Log::class),
            ),
            ['https://site.test'],
            self::CDN,
        );

        $source = new SourceTree($this->source, $this->config);

        return new PodcastFrontmatter($rewriter, $this->manifest, $source, $this->state);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function event(array $metadata): RenderEvent
    {
        return new RenderEvent('PRE_RENDER', 'content/ep1.md', '/ep1.html', $metadata);
    }

    // fillEvicted (PRE_RENDER 40)

    public function testFillEvictedReplacesTheFileWithTheUrlAndFillsSizeTypeAndDuration(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry());
        $event = $this->event(['audio_file' => 'assets/ep1.mp3']);

        $this->frontmatter(false)->fillEvicted($event);

        self::assertSame([
            'audio_file' => self::URL,
            'audio_size' => 1234,
            'audio_type' => 'audio/mpeg',
            'itunes_duration' => '12:34',
        ], $event->metadata);
    }

    public function testFillEvictedKeepsValuesTheFrontmatterAlreadySets(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry());
        $event = $this->event([
            'audio_file' => 'assets/ep1.mp3',
            'audio_size' => 999,
            'audio_type' => 'audio/x-custom',
            'itunes_duration' => '1:00',
        ]);

        $this->frontmatter(false)->fillEvicted($event);

        self::assertSame(self::URL, $event->metadata['audio_file']);
        self::assertSame(999, $event->metadata['audio_size']);
        self::assertSame('audio/x-custom', $event->metadata['audio_type']);
        self::assertSame('1:00', $event->metadata['itunes_duration']);
    }

    public function testFillEvictedFillsOnlyTheKeysThatAreAbsent(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry());
        $event = $this->event(['audio_file' => '/assets/ep1.mp3', 'audio_size' => 5, 'audio_type' => null]);

        $this->frontmatter(false)->fillEvicted($event);

        self::assertSame(5, $event->metadata['audio_size']);
        self::assertSame('audio/mpeg', $event->metadata['audio_type']);
        self::assertSame('12:34', $event->metadata['itunes_duration']);
    }

    public function testFillEvictedSkipsDurationWhenTheManifestHasNone(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry(null));
        $event = $this->event(['audio_file' => 'assets/ep1.mp3']);

        $this->frontmatter(false)->fillEvicted($event);

        self::assertArrayNotHasKey('itunes_duration', $event->metadata);
        self::assertSame(1234, $event->metadata['audio_size']);
    }

    public function testFillEvictedHandlesVideoFiles(): void
    {
        $this->manifest->put(
            'assets/clip.mp4',
            new ManifestEntry(77, str_repeat('a', 64), str_repeat('b', 64), 'video/mp4'),
        );
        $event = $this->event(['video_file' => 'assets/clip.mp4']);

        $this->frontmatter(false)->fillEvicted($event);

        self::assertSame(self::CDN . '/site/assets/clip.mp4', $event->metadata['video_file']);
        self::assertSame(77, $event->metadata['video_size']);
        self::assertSame('video/mp4', $event->metadata['video_type']);
    }

    public function testFillEvictedLeavesAFileWhoseSourceStillExistsInANormalBuild(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry());
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');
        $event = $this->event(['audio_file' => 'assets/ep1.mp3']);

        $this->frontmatter(false)->fillEvicted($event);

        self::assertSame(['audio_file' => 'assets/ep1.mp3'], $event->metadata);
    }

    public function testFillEvictedRewritesALocalSourceInADeploy(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry());
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');
        $event = $this->event(['audio_file' => 'assets/ep1.mp3']);

        $this->frontmatter(true)->fillEvicted($event);

        self::assertSame(self::URL, $event->metadata['audio_file']);
    }

    public function testFillEvictedIgnoresPathsNotInTheManifest(): void
    {
        $event = $this->event(['audio_file' => 'assets/unknown.mp3']);

        $this->frontmatter(true)->fillEvicted($event);

        self::assertSame(['audio_file' => 'assets/unknown.mp3'], $event->metadata);
    }

    public function testFillEvictedIgnoresNonStringAndAbsentValues(): void
    {
        $event = $this->event(['audio_file' => ['assets/ep1.mp3'], 'title' => 'x']);

        $this->frontmatter(true)->fillEvicted($event);

        self::assertSame(['audio_file' => ['assets/ep1.mp3'], 'title' => 'x'], $event->metadata);
    }

    public function testFillEvictedLeavesRemoteUrlsAlone(): void
    {
        $event = $this->event(['audio_file' => 'https://other.example.com/ep1.mp3']);

        $this->frontmatter(true)->fillEvicted($event);

        self::assertSame(['audio_file' => 'https://other.example.com/ep1.mp3'], $event->metadata);
    }

    // rewriteAndCapture (PRE_RENDER 60)

    public function testRewriteAndCaptureRewritesTheAudioUrlTheLocalPackageGenerated(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry());
        $event = $this->event(['audio_url' => 'assets/ep1.mp3']);

        $this->frontmatter(true)->rewriteAndCapture($event);

        self::assertSame(self::URL, $event->metadata['audio_url']);
    }

    public function testRewriteAndCaptureRewritesVideoUrlAndLeavesRemoteUrlsAlone(): void
    {
        $this->manifest->put(
            'assets/clip.mp4',
            new ManifestEntry(1, str_repeat('a', 64), str_repeat('b', 64), 'video/mp4'),
        );
        $event = $this->event(['video_url' => '/assets/clip.mp4', 'audio_url' => 'https://elsewhere.test/x.mp3']);

        $this->frontmatter(true)->rewriteAndCapture($event);

        self::assertSame(self::CDN . '/site/assets/clip.mp4', $event->metadata['video_url']);
        self::assertSame('https://elsewhere.test/x.mp3', $event->metadata['audio_url']);
    }

    public function testRewriteAndCaptureTreatsTheFourPodcastKeysAsPathsNotUrls(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry());
        $event = $this->event([
            'audio_file' => '/assets/ep1.mp3',
            'video_file' => '/assets/ep1.mp3',
            'audio_url' => '/assets/ep1.mp3',
            'video_url' => '/assets/ep1.mp3',
            'other' => '/assets/ep1.mp3',
        ]);

        $this->frontmatter(true)->rewriteAndCapture($event);

        self::assertSame('/assets/ep1.mp3', $event->metadata['audio_file']);
        self::assertSame('/assets/ep1.mp3', $event->metadata['video_file']);
        self::assertSame(self::URL, $event->metadata['audio_url']);
        self::assertSame(self::URL, $event->metadata['video_url']);
        self::assertSame(self::URL, $event->metadata['other']);
    }

    public function testRewriteAndCaptureRewritesGenericMetadataIncludingNestedArrays(): void
    {
        $this->manifest->put('assets/ep1.mp3', $this->entry());
        $event = $this->event([
            'og_audio' => '/assets/ep1.mp3',
            'schema' => ['contentUrl' => 'https://site.test/assets/ep1.mp3?v=2', 'name' => 'Episode'],
            'count' => 3,
        ]);

        $this->frontmatter(false)->rewriteAndCapture($event);

        self::assertSame(self::URL, $event->metadata['og_audio']);
        self::assertSame(self::URL . '?v=2', $event->metadata['schema']['contentUrl']);
        self::assertSame('Episode', $event->metadata['schema']['name']);
        self::assertSame(3, $event->metadata['count']);
    }

    /**
     * What the podcast package leaves in the metadata after PRE_RENDER 50 for a local file.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function handled(string $kind, string $path, array $extra = [], int $length = 1): array
    {
        return [
            "{$kind}_file" => $path,
            "{$kind}_url" => '/' . $path,
            'media_length' => $length,
        ] + $extra;
    }

    public function testRewriteAndCaptureMarksAFileThePodcastHandledAsTaggedWithItsLengthAndDuration(): void
    {
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');
        $event = $this->event($this->handled('audio', 'assets/ep1.mp3', ['itunes_duration' => '45:00'], 4321));

        $this->frontmatter(false)->rewriteAndCapture($event);

        self::assertSame(['assets/ep1.mp3' => 4321], $this->state->tagged());
        self::assertSame(['assets/ep1.mp3' => '45:00'], $this->state->durations());
    }

    public function testRewriteAndCaptureAcceptsTheLeadingSlashFormAndAPercentEncodedUrl(): void
    {
        file_put_contents($this->source . '/assets/my ep.mp3', 'x');
        $event = $this->event([
            'audio_file' => '/assets/my ep.mp3',
            'audio_url' => '/assets/my%20ep.mp3',
            'media_length' => 7,
        ]);

        $this->frontmatter(false)->rewriteAndCapture($event);

        self::assertSame(['assets/my ep.mp3' => 7], $this->state->tagged());
    }

    public function testRewriteAndCaptureDoesNotTagWhenThePodcastDidNotSetTheUrlOrTheLength(): void
    {
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');

        foreach (
            [
                ['audio_file' => 'assets/ep1.mp3'],
                ['audio_file' => 'assets/ep1.mp3', 'media_length' => 1],
                ['audio_file' => 'assets/ep1.mp3', 'audio_url' => '/assets/ep1.mp3'],
                ['audio_file' => 'assets/ep1.mp3', 'audio_url' => '/assets/ep1.mp3', 'media_length' => '1'],
                ['audio_file' => 'assets/ep1.mp3', 'audio_url' => '/elsewhere/ep1.mp3', 'media_length' => 1],
                ['audio_file' => 'assets/ep1.mp3', 'video_url' => '/assets/ep1.mp3', 'media_length' => 1],
            ] as $metadata
        ) {
            $this->frontmatter(false)->rewriteAndCapture($this->event($metadata));
        }

        self::assertSame([], $this->state->tagged());
    }

    public function testRewriteAndCaptureReadsAudioFileButExpectsVideoUrlWhenBothFilesAreSet(): void
    {
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');
        file_put_contents($this->source . '/assets/clip.mp4', 'x');
        // The podcast package takes audio_file as the media path, yet writes video_url because video_file is set.
        $event = $this->event([
            'audio_file' => 'assets/ep1.mp3',
            'video_file' => 'assets/clip.mp4',
            'video_url' => '/assets/ep1.mp3',
            'media_length' => 1,
        ]);

        $this->frontmatter(false)->rewriteAndCapture($event);

        self::assertSame(['assets/ep1.mp3' => 1], $this->state->tagged());
    }

    public function testRewriteAndCaptureIgnoresAnAudioUrlWhenVideoFileIsAlsoSet(): void
    {
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');
        $event = $this->event([
            'audio_file' => 'assets/ep1.mp3',
            'video_file' => 'assets/clip.mp4',
            'audio_url' => '/assets/ep1.mp3',
            'media_length' => 1,
        ]);

        $this->frontmatter(false)->rewriteAndCapture($event);

        self::assertSame([], $this->state->tagged());
    }

    public function testRewriteAndCaptureTagsAVideoFileWhenThereIsNoAudioFile(): void
    {
        file_put_contents($this->source . '/assets/clip.mp4', 'x');

        $this->frontmatter(false)->rewriteAndCapture($this->event($this->handled('video', 'assets/clip.mp4')));

        self::assertSame(['assets/clip.mp4' => 1], $this->state->tagged());
    }

    public function testRewriteAndCaptureRecordsAnIntegerDurationAsAString(): void
    {
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');
        $event = $this->event($this->handled('audio', 'assets/ep1.mp3', ['itunes_duration' => 2700]));

        $this->frontmatter(false)->rewriteAndCapture($event);

        self::assertSame(['assets/ep1.mp3' => '2700'], $this->state->durations());
    }

    public function testRewriteAndCaptureTagsWithoutADurationWhenNoneIsSet(): void
    {
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');

        foreach ([[], ['itunes_duration' => ''], ['itunes_duration' => null], ['itunes_duration' => 1.5]] as $extra) {
            $event = $this->event($this->handled('audio', 'assets/ep1.mp3', $extra));
            $this->frontmatter(false)->rewriteAndCapture($event);
        }

        self::assertSame(['assets/ep1.mp3' => 1], $this->state->tagged());
        self::assertSame([], $this->state->durations());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedDurations(): array
    {
        return [
            'markup' => ['<script>alert(1)</script>'],
            'letters' => ['about an hour'],
            'too many parts' => ['1:2:3:4'],
            'long seconds' => ['1:234'],
            'newline' => ["12:34\n"],
            'negative' => ['-5'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedDurations')]
    public function testRewriteAndCaptureIgnoresADurationThatFailsThePattern(string $duration): void
    {
        file_put_contents($this->source . '/assets/ep1.mp3', 'x');
        $event = $this->event($this->handled('audio', 'assets/ep1.mp3', ['itunes_duration' => $duration]));

        $this->frontmatter(false)->rewriteAndCapture($event);

        self::assertSame(['assets/ep1.mp3' => 1], $this->state->tagged());
        self::assertSame([], $this->state->durations());
    }

    public function testRewriteAndCaptureDoesNotTagFilesWithoutALocalSourceOrADesignatedExtension(): void
    {
        file_put_contents($this->source . '/assets/notes.txt', 'x');

        $this->frontmatter(false)->rewriteAndCapture($this->event($this->handled('audio', 'assets/gone.mp3')));
        $this->frontmatter(false)->rewriteAndCapture($this->event($this->handled('video', 'assets/notes.txt')));

        self::assertSame([], $this->state->tagged());
    }

    public function testRewriteAndCaptureDoesNotTagRemoteAudioFiles(): void
    {
        $event = $this->event(['audio_file' => 'https://cdn.example.com/site/assets/ep1.mp3']);

        $this->frontmatter(false)->rewriteAndCapture($event);

        self::assertSame([], $this->state->tagged());
    }
}
