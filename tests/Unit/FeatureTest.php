<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit;

use Calevans\Gallery\Events\CollectImagesEvent;
use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Console\InvocationContext;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Feature;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Offload\SiteSetup;
use Calevans\StaticForgeS3\Storage\ObjectStore;
use Calevans\StaticForgeS3\Tests\Support\DeployApplication;
use Calevans\StaticForgeS3\Tests\Support\HookedObjectStore;
use Calevans\StaticForgeS3\Tests\Support\InMemoryObjectStore;
use Calevans\StaticForgeS3\Tests\Support\ThrowingCollectImagesEvent;
use Calevans\StaticForgeS3\Tests\Support\ThrowingRenderEvent;
use Calevans\StaticForgeS3\Tests\TestCase;
use EICC\StaticForge\Core\EventManager;
use EICC\StaticForge\Core\Events\Event;
use EICC\StaticForge\Core\Events\RenderEvent;
use EICC\StaticForge\Core\Events\UploadCheckFileEvent;
use EICC\Utils\Container;
use EICC\Utils\Log;
use Symfony\Component\Console\Output\BufferedOutput;

final class FeatureTest extends TestCase
{
    private const CDN = 'https://cdn.example.com';
    private const EP1_URL = self::CDN . '/site/assets/ep1.mp3';
    private const DEPLOY = ['staticforge', 'site:upload'];
    private const DRY_RUN = ['staticforge', 'site:upload', '--test'];
    private const NOT_DEPLOY = ['staticforge', 'site:render'];

    /** @var array<string, mixed> */
    private array $originalEnv;
    private string $root;
    private string $source;
    private string $build;
    private Container $container;
    private InMemoryObjectStore $store;
    private BufferedOutput $output;
    private BuildState $state;
    private EventManager $manager;
    private Log $log;

    /** @var list<array{string, string}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->originalEnv = $_ENV;
        foreach (['S3_ENDPOINT', 'S3_REGION', 'S3_ACCESS_KEY', 'S3_SECRET_KEY', 'SITE_BASE_URL'] as $name) {
            unset($_ENV[$name]);
        }
        $_ENV['S3_BUCKET'] = 'bucket';

        $this->root = sys_get_temp_dir() . '/sf3-feature-' . bin2hex(random_bytes(6));
        $this->source = $this->root . '/content';
        $this->build = $this->root . '/public';
        mkdir($this->source, 0755, true);
        mkdir($this->build, 0755, true);

        $log = $this->createMock(Log::class);
        $log->method('log')->willReturnCallback(function (string $level, string $message): void {
            $this->logs[] = [$level, $message];
        });

        $this->container = new Container();
        $this->container->setVariable('app_root', $this->root);
        $this->container->setVariable('SOURCE_DIR', $this->source);
        $this->container->setVariable('OUTPUT_DIR', $this->build);
        $this->container->setVariable('SITE_BASE_URL', 'https://site.test');
        $this->container->setVariable('site_config', [
            's3_offload' => ['extensions' => ['mp3', 'mp4'], 'public_url' => self::CDN, 'prefix' => 'site'],
        ]);

        $this->store = new InMemoryObjectStore();
        $this->output = new BufferedOutput();
        $this->state = new BuildState();
        $this->manager = new EventManager();
        $this->log = $log;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->originalEnv;
        $this->removeTree($this->root);
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $this->removeTree($path . '/' . $item);
            }
        }
        rmdir($path);
    }

    /**
     * @param list<string> $argv
     */
    private function boot(array $argv = self::DEPLOY, ?ObjectStore $store = null): Feature
    {
        $invocation = new InvocationContext($argv);
        $invocation->attach(DeployApplication::create());

        $feature = new Feature(
            $this->container,
            $this->log,
            new SiteSetup($this->container, $store ?? $this->store),
            $this->state,
            $invocation,
            $this->output,
        );
        $feature->setContainer($this->container);
        $feature->register($this->manager);

        return $feature;
    }

    private function write(string $file, string $body): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $body);
    }

    private function source(string $path, string $body = 'AAA'): void
    {
        $this->write($this->source . '/' . $path, $body);
    }

    private function built(string $path, string $body = 'AAA'): void
    {
        $this->write($this->build . '/' . $path, $body);
    }

    private function media(string $path, string $body = 'AAA'): void
    {
        $this->source($path, $body);
        $this->built($path, $body);
    }

    /**
     * @param list<string> $paths entries recorded as uploaded 3-byte 'AAA' files
     */
    private function manifest(array $paths): void
    {
        $manifest = MediaManifest::load(
            $this->root . '/' . MediaManifest::FILENAME,
            new ManifestLocation('bucket', null, 'site'),
        );
        foreach ($paths as $path) {
            $sha = hash('sha256', 'AAA');
            $manifest->put($path, new ManifestEntry(3, $sha, $sha, 'audio/mpeg', '10:00'));
        }
        $manifest->save();
    }

    /**
     * @return list<string>
     */
    private function errors(): array
    {
        return array_values(array_map(
            static fn (array $log): string => $log[1],
            array_filter($this->logs, static fn (array $log): bool => $log[0] === 'ERROR'),
        ));
    }

    private function preLoop(): void
    {
        $this->manager->fire('PRE_LOOP', new Event('PRE_LOOP'));
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function preRender(array $metadata): RenderEvent
    {
        $event = new RenderEvent('PRE_RENDER', 'content/ep1.md', '/ep1.html', $metadata);
        $this->manager->fire('PRE_RENDER', $event);

        return $event;
    }

    private function render(string $name, string $html): RenderEvent
    {
        $event = new RenderEvent($name, 'content/ep1.md', '/ep1.html', [], $html);
        $this->manager->fire($name, $event);

        return $event;
    }

    private function upload(string $path = 'index.html', ?string $localPath = null): UploadCheckFileEvent
    {
        $event = new UploadCheckFileEvent(
            'UPLOAD_CHECK_FILE',
            $path,
            $localPath ?? $this->build . '/' . $path,
            '/remote/' . $path,
            'hash',
            null,
            true,
        );
        $this->manager->fire('UPLOAD_CHECK_FILE', $event);

        return $event;
    }

    /**
     * Deploy with ep1.mp3 in source and build, a page that links to it, and nothing in the manifest yet.
     *
     * @param list<string> $argv
     */
    private function pendingDeploy(array $argv = self::DEPLOY): void
    {
        $this->media('assets/ep1.mp3');
        $this->built('index.html', '<html></html>');
        $this->boot($argv);
        $this->preLoop();
        $this->render('POST_RENDER', '<audio src="/assets/ep1.mp3"></audio>');
    }

    // Registration

    public function testRegisterWiresEachListenerAtItsDocumentedPriority(): void
    {
        $this->boot();

        $priorities = static fn (array $listeners): array => array_column($listeners, 'priority');

        self::assertSame([100], $priorities($this->manager->getListeners('PRE_LOOP')));
        self::assertSame([40, 60], $priorities($this->manager->getListeners('PRE_RENDER')));
        self::assertSame([100], $priorities($this->manager->getListeners('MARKDOWN_CONVERTED')));
        self::assertSame([90, 999], $priorities($this->manager->getListeners('POST_RENDER')));
        self::assertSame([100], $priorities($this->manager->getListeners('UPLOAD_CHECK_FILE')));
    }

    public function testRegisterAndConstructionDoNothingElse(): void
    {
        $this->media('assets/ep1.mp3');

        $this->boot();

        self::assertSame([], $this->logs);
        self::assertSame('', $this->output->fetch());
        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/ep1.mp3');
    }

    public function testFeatureDescribesItsNameAndRequiredConfiguration(): void
    {
        $feature = $this->boot();

        self::assertSame('S3MediaOffload', $feature->getName());
        self::assertSame(['s3_offload.extensions'], $feature->getRequiredConfig());
        self::assertSame(['S3_BUCKET'], $feature->getRequiredEnv());
        self::assertStringContainsString(
            'extensions: [mp3, mp4]',
            (string) $feature->getConfigHelp('s3_offload.extensions'),
        );
        self::assertNull($feature->getConfigHelp('s3_offload.prefix'));
    }

    // Inert when unconfigured

    public function testUnconfiguredSiteIsCompletelyInertAndSilent(): void
    {
        $this->container->updateVariable('site_config', []);
        unset($_ENV['S3_BUCKET']);
        $this->media('assets/ep1.mp3');
        $this->built('index.html', '<html></html>');
        $this->boot();

        $this->preLoop();
        $metadata = ['audio_file' => 'assets/ep1.mp3', 'audio_url' => '/assets/ep1.mp3', 'og' => '/assets/ep1.mp3'];
        $pre = $this->preRender($metadata);
        $markdown = $this->render('MARKDOWN_CONVERTED', '<a href="/assets/ep1.mp3">x</a>');
        $post = $this->render('POST_RENDER', '<a href="/assets/ep1.mp3">x</a>');
        $first = $this->upload('index.html');
        $second = $this->upload('assets/ep1.mp3');

        self::assertSame($metadata, $pre->metadata);
        self::assertSame('<a href="/assets/ep1.mp3">x</a>', $markdown->renderedContent);
        self::assertSame('<a href="/assets/ep1.mp3">x</a>', $post->renderedContent);
        foreach ([$first, $second] as $event) {
            self::assertFalse($event->handled);
            self::assertFalse($event->skipUpload);
        }
        self::assertSame([], $this->logs);
        self::assertSame('', $this->output->fetch());
        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/ep1.mp3');
        self::assertFileDoesNotExist($this->root . '/' . MediaManifest::FILENAME);
    }

    public function testUnconfiguredGateRunsBeforeTheBuildRootIsDerived(): void
    {
        $this->container->updateVariable('site_config', []);
        $this->boot();
        $this->preLoop();

        $event = $this->upload('index.html', '/somewhere/else/entirely.html');

        self::assertFalse($event->handled);
        self::assertFalse($event->skipUpload);
    }

    public function testListenersBeforePreLoopLeaveEventsAloneAndLogNothing(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot();

        $pre = $this->preRender(['audio_file' => 'assets/ep1.mp3']);
        $post = $this->render('POST_RENDER', '<a href="/assets/ep1.mp3">x</a>');

        self::assertSame(['audio_file' => 'assets/ep1.mp3'], $pre->metadata);
        self::assertSame('<a href="/assets/ep1.mp3">x</a>', $post->renderedContent);
        self::assertSame([], $this->logs);
    }

    public function testUploadCheckBeforePreLoopRefusesToUpload(): void
    {
        $this->boot();

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('did not initialise');

        $this->upload();
    }

    // Config and manifest problems

    public function testInvalidConfigLogsOneErrorAtPreLoopAndRewritesNothing(): void
    {
        unset($_ENV['S3_BUCKET']);
        $this->manifest(['assets/ep1.mp3']);
        $this->boot();

        $this->preLoop();
        $pre = $this->preRender(['audio_file' => 'assets/ep1.mp3']);
        $post = $this->render('POST_RENDER', '<a href="/assets/ep1.mp3">x</a>');

        self::assertCount(1, $this->logs);
        self::assertCount(1, $this->errors());
        self::assertStringContainsString('S3_BUCKET is required in .env', $this->errors()[0]);
        self::assertStringContainsString('media references will not be rewritten', $this->errors()[0]);
        self::assertSame(['audio_file' => 'assets/ep1.mp3'], $pre->metadata);
        self::assertSame('<a href="/assets/ep1.mp3">x</a>', $post->renderedContent);
    }

    public function testInvalidConfigMakesTheDeployFail(): void
    {
        unset($_ENV['S3_BUCKET']);
        $this->built('index.html', 'x');
        $this->boot();
        $this->preLoop();

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('S3_BUCKET is required in .env');

        $this->upload();
    }

    public function testManifestWithoutAnOffloadBlockIsAConfigErrorInBuildAndDeploy(): void
    {
        $this->container->updateVariable('site_config', []);
        $this->manifest(['assets/ep1.mp3']);
        $this->built('index.html', 'x');
        $this->boot();

        $this->preLoop();

        self::assertCount(1, $this->errors());
        self::assertStringContainsString(
            's3-media.json exists but siteconfig has no s3_offload block',
            $this->errors()[0],
        );

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('siteconfig has no s3_offload block');

        $this->upload();
    }

    public function testMalformedManifestLogsOneErrorAndFailsTheDeploy(): void
    {
        $this->write($this->root . '/' . MediaManifest::FILENAME, '{not json');
        $this->built('index.html', 'x');
        $this->boot();

        $this->preLoop();
        $post = $this->render('POST_RENDER', '<a href="/assets/ep1.mp3">x</a>');

        self::assertCount(1, $this->errors());
        self::assertStringContainsString('not valid JSON', $this->errors()[0]);
        self::assertSame('<a href="/assets/ep1.mp3">x</a>', $post->renderedContent);

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('not valid JSON');

        $this->upload();
    }

    public function testManifestForAnotherLocationIsRejectedInBuildAndDeploy(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $_ENV['S3_BUCKET'] = 'a-different-bucket';
        $this->built('index.html', 'x');
        $this->boot();

        $this->preLoop();
        $post = $this->render('POST_RENDER', '<a href="/assets/ep1.mp3">x</a>');

        self::assertCount(1, $this->errors());
        self::assertStringContainsString('is for bucket "bucket"', $this->errors()[0]);
        self::assertStringContainsString('a-different-bucket', $this->errors()[0]);
        self::assertSame('<a href="/assets/ep1.mp3">x</a>', $post->renderedContent);

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('a-different-bucket');

        $this->upload();
    }

    public function testMissingAppRootIsAConfigurationProblemLoggedOnceThatFailsTheDeploy(): void
    {
        $this->container->removeVariable('app_root');
        $this->boot();

        $this->preLoop();

        self::assertCount(1, $this->errors());
        self::assertStringContainsString('app_root is not set', $this->errors()[0]);
        self::assertStringContainsString('media references will not be rewritten', $this->errors()[0]);

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('app_root is not set');

        $this->upload();
    }

    public function testUnexpectedPreLoopFailureIsCaughtLoggedOnceAndBlocksTheDeploy(): void
    {
        $this->container = new class extends Container {
            public function getVariable(string $key): mixed
            {
                if ($key === 'site_config') {
                    throw new \RuntimeException('boom');
                }

                return parent::getVariable($key);
            }
        };
        $this->container->setVariable('OUTPUT_DIR', $this->build);
        $this->boot();

        $this->preLoop();

        self::assertCount(1, $this->errors());
        self::assertStringContainsString('failed to prepare the build: boom', $this->errors()[0]);

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('did not initialise');

        $this->upload();
    }

    public function testMissingSourceDirIsCaughtAtPreLoopForAConfiguredSite(): void
    {
        $this->container->removeVariable('SOURCE_DIR');
        $this->boot();

        $this->preLoop();

        self::assertCount(1, $this->errors());
        self::assertStringContainsString('SOURCE_DIR is not set', $this->errors()[0]);
    }

    // PRE_LOOP

    public function testPreLoopStartsEachBuildWithAFreshState(): void
    {
        $this->source('assets/ep1.mp3');
        $this->boot();
        $this->preLoop();
        $this->preRender([
            'audio_file' => 'assets/ep1.mp3',
            'audio_url' => '/assets/ep1.mp3',
            'media_length' => 5,
            'itunes_duration' => '9:00',
        ]);
        $this->render('POST_RENDER', '<a href="/assets/ep1.mp3">x</a><a href="/assets/ghost.mp3">y</a>');
        self::assertSame(['assets/ep1.mp3' => 5], $this->state->tagged());
        self::assertSame(['assets/ep1.mp3' => '9:00'], $this->state->durations());
        self::assertSame(['assets/ghost.mp3'], $this->state->unresolved());

        $this->preLoop();

        self::assertSame([], $this->state->tagged());
        self::assertSame([], $this->state->durations());
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testPreLoopDiscardsTheResolverMemoSoALaterBuildSeesChangedSources(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->source('assets/ep1.mp3');
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        $html = '<audio src="/assets/ep1.mp3"></audio>';

        $local = $this->render('POST_RENDER', $html);
        unlink($this->source . '/assets/ep1.mp3');
        $stale = $this->render('POST_RENDER', $html);
        $this->preLoop();
        $fresh = $this->render('POST_RENDER', $html);

        self::assertSame($html, $local->renderedContent);
        self::assertSame($html, $stale->renderedContent);
        self::assertSame('<audio src="' . self::EP1_URL . '"></audio>', $fresh->renderedContent);
    }

    public function testStaleInvariantStateFromAnEarlierBuildDoesNotFailALaterDeploy(): void
    {
        $this->source('assets/ep1.mp3');
        $this->boot();
        $this->preLoop();
        $this->render('POST_RENDER', '<audio src="/assets/ep1.mp3"></audio>');
        unlink($this->source . '/assets/ep1.mp3');

        $this->preLoop();
        $this->built('index.html', 'x');
        $event = $this->upload();

        self::assertFalse($event->handled);
    }

    // PRE_RENDER 40 and 60

    public function testPreRenderFillsSizeTypeAndDurationForAnEvictedFileOnlyWhereAbsent(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $filled = $this->preRender(['audio_file' => 'assets/ep1.mp3']);
        $partial = $this->preRender(
            ['audio_file' => 'assets/ep1.mp3', 'audio_size' => 99, 'itunes_duration' => '1:00'],
        );

        self::assertSame([
            'audio_file' => self::EP1_URL,
            'audio_size' => 3,
            'audio_type' => 'audio/mpeg',
            'itunes_duration' => '10:00',
        ], $filled->metadata);
        self::assertSame(self::EP1_URL, $partial->metadata['audio_file']);
        self::assertSame(99, $partial->metadata['audio_size']);
        self::assertSame('audio/mpeg', $partial->metadata['audio_type']);
        self::assertSame('1:00', $partial->metadata['itunes_duration']);
    }

    public function testPreRenderRunsBeforeThePodcastPackageAndRewriteRunsAfterIt(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        $podcast = new class {
            /** @var array<string, mixed> */
            public array $seen = [];

            public function handle(RenderEvent $event): void
            {
                $this->seen = $event->metadata;
                $event->metadata['audio_url'] = 'assets/ep1.mp3';
            }
        };
        $this->manager->registerListener('PRE_RENDER', [$podcast, 'handle'], 50);

        $event = $this->preRender(['audio_file' => 'assets/ep1.mp3']);

        self::assertSame(self::EP1_URL, $podcast->seen['audio_file']);
        self::assertSame(3, $podcast->seen['audio_size']);
        self::assertArrayNotHasKey('audio_url', $podcast->seen);
        self::assertSame(self::EP1_URL, $event->metadata['audio_url']);
    }

    public function testPreRenderRewritesAudioUrlAndGenericMetadataInADeploy(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot();
        $this->preLoop();

        $event = $this->preRender([
            'audio_url' => '/assets/ep1.mp3',
            'og_audio' => 'https://site.test/assets/ep1.mp3?sfcb=1',
            'nested' => ['links' => ['/assets/ep1.mp3', 'unrelated']],
            'title' => 'Episode 1',
        ]);

        self::assertSame(self::EP1_URL, $event->metadata['audio_url']);
        self::assertSame(self::EP1_URL . '?sfcb=1', $event->metadata['og_audio']);
        self::assertSame([self::EP1_URL, 'unrelated'], $event->metadata['nested']['links']);
        self::assertSame('Episode 1', $event->metadata['title']);
    }

    public function testPreRenderCapturesTaggedFileAndDurationForALocalOffloadableFile(): void
    {
        $this->source('assets/ep1.mp3');
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $event = $this->preRender([
            'audio_file' => 'assets/ep1.mp3',
            'audio_url' => '/assets/ep1.mp3',
            'media_length' => 5,
            'itunes_duration' => '45:10',
        ]);

        self::assertSame('assets/ep1.mp3', $event->metadata['audio_file']);
        self::assertSame(['assets/ep1.mp3' => 5], $this->state->tagged());
        self::assertSame(['assets/ep1.mp3' => '45:10'], $this->state->durations());
    }

    public function testPreRenderLeavesAnEvictedFileOutOfTheTaggedSet(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $this->preRender(['audio_file' => 'assets/ep1.mp3']);

        self::assertSame([], $this->state->tagged());
    }

    public function testPreRenderListenerFailuresAreCaughtLoggedOnceEachAndLeaveTheEventUnchanged(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot();
        $this->preLoop();
        $event = new ThrowingRenderEvent(
            'PRE_RENDER',
            'content/ep1.md',
            '/ep1.html',
            ['audio_file' => 'assets/ep1.mp3'],
        );
        $event->armed = true;

        $this->manager->fire('PRE_RENDER', $event);

        $errors = $this->errors();
        self::assertCount(2, $errors);
        self::assertStringContainsString('failed to prepare media for content/ep1.md: metadata exploded', $errors[0]);
        self::assertStringContainsString(
            'failed to rewrite metadata for content/ep1.md: metadata exploded',
            $errors[1],
        );
        $event->armed = false;
        self::assertSame(['audio_file' => 'assets/ep1.mp3'], $event->metadata);
    }

    // Gallery integration

    private function galleryConfig(): void
    {
        $this->container->updateVariable('site_config', [
            's3_offload' => ['extensions' => ['jpg', 'png'], 'public_url' => self::CDN, 'prefix' => 'site'],
        ]);
    }

    /**
     * @param list<string> $paths
     */
    private function offloadImages(array $paths): void
    {
        $manifest = MediaManifest::load(
            $this->root . '/' . MediaManifest::FILENAME,
            new ManifestLocation('bucket', null, 'site'),
        );
        $sha = hash('sha256', 'AAA');
        foreach ($paths as $path) {
            $manifest->put($path, new ManifestEntry(3, $sha, $sha, 'image/jpeg'));
        }
        $manifest->save();
    }

    /**
     * @param list<string> $files
     */
    private function collectImages(string $galleryPath, array $files = []): CollectImagesEvent
    {
        $event = new CollectImagesEvent($galleryPath, $files);
        $this->manager->fire('GALLERY_COLLECT_IMAGES', $event);

        return $event;
    }

    public function testGalleryListenerIsRegisteredAtPriority100(): void
    {
        $this->boot();

        self::assertSame([100], array_column($this->manager->getListeners('GALLERY_COLLECT_IMAGES'), 'priority'));
    }

    public function testGalleryListenerAddsOffloadedImagesRelativeToTheGalleryPath(): void
    {
        $this->galleryConfig();
        $this->offloadImages([
            'assets/images/trip/a.jpg',
            'assets/images/trip/day2/b.jpg',
            'assets/images/trip2/c.jpg',
        ]);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $event = $this->collectImages('assets/images/trip', ['on-disk.jpg']);

        self::assertSame(['on-disk.jpg', 'a.jpg', 'day2/b.jpg'], $event->files);
        self::assertSame([], $this->logs);
    }

    public function testGalleryListenerIgnoresEventsThatAreNotCollectImagesEvents(): void
    {
        $this->galleryConfig();
        $this->offloadImages(['assets/images/trip/a.jpg']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        $event = new Event('GALLERY_COLLECT_IMAGES');

        $this->manager->fire('GALLERY_COLLECT_IMAGES', $event);

        self::assertSame([], $this->logs);
        self::assertSame([], $this->state->failures());
    }

    public function testGalleryListenerDoesNothingBeforePreLoop(): void
    {
        $this->galleryConfig();
        $this->offloadImages(['assets/images/trip/a.jpg']);
        $this->boot(self::NOT_DEPLOY);

        $event = $this->collectImages('assets/images/trip');

        self::assertSame([], $event->files);
        self::assertSame([], $this->logs);
    }

    public function testGalleryListenerDoesNothingWhenS3IsNotConfigured(): void
    {
        $this->container->updateVariable('site_config', []);
        unset($_ENV['S3_BUCKET']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $event = $this->collectImages('assets/images/trip');

        self::assertSame([], $event->files);
        self::assertSame([], $this->logs);
        self::assertSame([], $this->state->failures());
    }

    public function testGalleryListenerDoesNothingWhenTheConfigurationIsInvalid(): void
    {
        $this->container->updateVariable('site_config', ['s3_offload' => ['extensions' => 'nope']]);
        $this->offloadImages(['assets/images/trip/a.jpg']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        $this->logs = [];
        $this->state->reset();

        $event = $this->collectImages('assets/images/trip');

        self::assertSame([], $event->files);
        self::assertSame([], $this->logs);
    }

    public function testGalleryListingFailureIsLoggedRecordedAndStopsALaterDeploy(): void
    {
        $this->galleryConfig();
        $this->offloadImages(['assets/images/trip/a.jpg']);
        $this->media('assets/ep1.jpg');
        $this->built('index.html', 'x');
        $this->boot(self::DEPLOY);
        $this->preLoop();
        $event = new ThrowingCollectImagesEvent('assets/images/trip', []);
        $event->armed = true;

        $this->manager->fire('GALLERY_COLLECT_IMAGES', $event);

        self::assertCount(1, $this->errors());
        self::assertStringContainsString(
            'failed to list offloaded gallery images for assets/images/trip: listing failed',
            $this->errors()[0],
        );
        self::assertCount(1, $this->state->failures());

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('could not be rewritten');
        $this->upload('index.html');
    }

    public function testRenderedGalleryWithPerSegmentEncodedPathsGetsS3Urls(): void
    {
        $this->galleryConfig();
        $this->offloadImages(['assets/images/my trip/a b.jpg', 'assets/images/my trip/day2/c&d.jpg']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $files = $this->collectImages('assets/images/my trip')->files;
        // Mirrors the gallery 3.1 `src` format: each path segment is rawurlencode()d.
        $html = '';
        foreach ($files as $file) {
            $src = '/' . implode('/', array_map(rawurlencode(...), explode('/', 'assets/images/my trip/' . $file)));
            $html .= '<img src="' . $src . '" alt="x">';
        }
        $markdown = $this->render('MARKDOWN_CONVERTED', $html);
        $post = $this->render('POST_RENDER', (string) $markdown->renderedContent);

        $expected = '<img src="' . self::CDN . '/site/assets/images/my%20trip/a%20b.jpg" alt="x">'
            . '<img src="' . self::CDN . '/site/assets/images/my%20trip/day2/c%26d.jpg" alt="x">';
        self::assertSame($expected, $markdown->renderedContent);
        self::assertSame($expected, $post->renderedContent);
        self::assertSame([], $this->state->unresolved());
    }

    public function testLoadMoreJsonIsRewrittenWithOrWithoutEscapedSlashes(): void
    {
        $this->galleryConfig();
        $this->offloadImages(['assets/images/trip/a.jpg', 'assets/images/trip/b.jpg']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        $images = [['src' => '/assets/images/trip/a.jpg', 'title' => 'A']];
        // The full flag set the gallery uses for its Load-more data.
        $galleryFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $unescaped = '<script>var more = ' . json_encode($images, $galleryFlags) . ';</script>';
        $escaped = '<script>var more = ' . json_encode($images) . ';</script>';

        $good = $this->render('POST_RENDER', $unescaped);
        $legacy = $this->render('POST_RENDER', $escaped);

        self::assertSame(
            '<script>var more = [{"src":"' . self::CDN . '/site/assets/images/trip/a.jpg","title":"A"}];</script>',
            $good->renderedContent,
        );
        self::assertSame(
            '<script>var more = [{"src":"' . str_replace('/', '\/', self::CDN . '/site/assets/images/trip/a.jpg')
                . '","title":"A"}];</script>',
            $legacy->renderedContent,
        );
    }

    public function testASiteWithoutTheGalleryNeverAttemptsToAutoloadItsClasses(): void
    {
        $script = __DIR__ . '/../Support/gallery_absent.php';

        $process = proc_open(
            [PHP_BINARY, $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertSame('ok', trim($stdout));
    }

    // MARKDOWN_CONVERTED and POST_RENDER

    public function testMarkdownConvertedRewritesHtmlReferencesToEvictedMedia(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $event = $this->render(
            'MARKDOWN_CONVERTED',
            '<p><a href="/assets/ep1.mp3">listen</a> <a href="/about">about</a></p>',
        );

        self::assertSame(
            '<p><a href="' . self::EP1_URL . '">listen</a> <a href="/about">about</a></p>',
            $event->renderedContent,
        );
    }

    public function testPostRenderRewritesAbsoluteSiteUrlsFromBothConfiguredBaseUrls(): void
    {
        $_ENV['SITE_BASE_URL'] = 'https://canonical.test';
        $this->manifest(['assets/ep1.mp3']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $event = $this->render(
            'POST_RENDER',
            '<a href="https://site.test/assets/ep1.mp3">a</a><a href="https://canonical.test/assets/ep1.mp3">b</a>'
            . '<a href="https://other.test/assets/ep1.mp3">c</a>',
        );

        self::assertSame(
            '<a href="' . self::EP1_URL . '">a</a><a href="' . self::EP1_URL . '">b</a>'
            . '<a href="https://other.test/assets/ep1.mp3">c</a>',
            $event->renderedContent,
        );
    }

    public function testRewritingBothHtmlEventsIsIdempotentAndRecordsNoSpuriousUnresolvedPaths(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        $html = '<audio src="/assets/ep1.mp3"></audio>';
        $event = new RenderEvent('MARKDOWN_CONVERTED', 'content/ep1.md', '/ep1.html', [], $html);

        $this->manager->fire('MARKDOWN_CONVERTED', $event);
        $this->manager->fire('POST_RENDER', $event);

        self::assertSame('<audio src="' . self::EP1_URL . '"></audio>', $event->renderedContent);
        self::assertSame([], $this->state->unresolved());
        self::assertSame([], $this->logs);
    }

    public function testMarkupInjectedAfterTheFirstPostRenderPassIsRewrittenByTheLatePass(): void
    {
        $this->manifest(['assets/ep1.mp3', 'assets/cover.mp3']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        // Stands in for a feature such as a popup that appends site chrome at POST_RENDER 100.
        $popup = new class () {
            public function handle(RenderEvent $event): void
            {
                $event->renderedContent .= '<img src="/assets/cover.mp3">';
            }
        };
        $this->manager->registerListener('POST_RENDER', [$popup, 'handle'], 100);

        $event = $this->render('POST_RENDER', '<a href="/assets/ep1.mp3">x</a>');

        self::assertSame(
            '<a href="' . self::EP1_URL . '">x</a><img src="' . self::CDN . '/site/assets/cover.mp3">',
            $event->renderedContent,
        );
        self::assertSame([], $this->state->unresolved());
    }

    public function testTheLatePassPromisesDesignatedMediaThatOnlyInjectedMarkupLinksToInADeploy(): void
    {
        $this->source('assets/ep1.mp3');
        $this->boot();
        $this->preLoop();
        $popup = new class () {
            public function handle(RenderEvent $event): void
            {
                $event->renderedContent .= '<img src="/assets/ep1.mp3">';
            }
        };
        $this->manager->registerListener('POST_RENDER', [$popup, 'handle'], 100);

        $event = $this->render('POST_RENDER', '<p>x</p>');

        self::assertSame('<p>x</p><img src="' . self::EP1_URL . '">', $event->renderedContent);
        self::assertSame(['assets/ep1.mp3'], $this->state->promised());
    }

    public function testTheLatePassLeavesOutputOnlyFilesAloneWithoutReportingThem(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        // Stands in for ResponsiveImages, which adds variants that exist only in the output after the first pass.
        $variants = new class () {
            public function handle(RenderEvent $event): void
            {
                $event->renderedContent .= '<source srcset="/assets/ep1-480w.mp3">';
            }
        };
        $this->manager->registerListener('POST_RENDER', [$variants, 'handle'], 150);

        $event = $this->render('POST_RENDER', '<a href="/assets/ep1.mp3">x</a>');

        self::assertSame(
            '<a href="' . self::EP1_URL . '">x</a><source srcset="/assets/ep1-480w.mp3">',
            $event->renderedContent,
        );
        self::assertSame([], $this->state->unresolved());
        self::assertSame([], $this->logs);
    }

    public function testTheLatePassDoesNotHideAnUnresolvedPathFromALaterNormalPass(): void
    {
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        $variants = new class () {
            public function handle(RenderEvent $event): void
            {
                $event->renderedContent .= '<img src="/assets/ghost.mp3">';
            }
        };
        $this->manager->registerListener('POST_RENDER', [$variants, 'handle'], 150);
        $this->render('POST_RENDER', '<p>first page</p>');
        self::assertSame([], $this->state->unresolved());
        self::assertSame([], $this->logs);
        $this->manager->unregisterListener('POST_RENDER', [$variants, 'handle']);

        $this->render('POST_RENDER', '<img src="/assets/ghost.mp3">');

        self::assertSame(['assets/ghost.mp3'], $this->state->unresolved());
    }

    public function testNormalBuildKeepsLocalUrlsWhileTheSourceStillExists(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->source('assets/ep1.mp3');
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $event = $this->render('POST_RENDER', '<audio src="/assets/ep1.mp3"></audio>');

        self::assertSame('<audio src="/assets/ep1.mp3"></audio>', $event->renderedContent);
    }

    public function testDeployRewritesUnuploadedDesignatedMediaAndMarksItPromised(): void
    {
        $this->source('assets/ep1.mp3');
        $this->boot();
        $this->preLoop();

        $event = $this->render('POST_RENDER', '<audio src="/assets/ep1.mp3"></audio>');

        self::assertSame('<audio src="' . self::EP1_URL . '"></audio>', $event->renderedContent);
        self::assertSame(['assets/ep1.mp3'], $this->state->promised());
    }

    public function testHtmlListenersLeaveNullContentAloneWithoutLogging(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot();
        $this->preLoop();
        $event = new RenderEvent('POST_RENDER', 'content/ep1.md', '/ep1.html', []);

        $this->manager->fire('MARKDOWN_CONVERTED', $event);
        $this->manager->fire('POST_RENDER', $event);

        self::assertNull($event->renderedContent);
        self::assertSame([], $this->logs);
    }

    public function testHtmlListenerFailuresAreCaughtAndLoggedOnceEach(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot();
        $this->preLoop();
        $event = new ThrowingRenderEvent(
            'POST_RENDER',
            'content/ep1.md',
            '/ep1.html',
            [],
            '<a href="/assets/ep1.mp3">x</a>',
        );
        $event->armed = true;

        $this->manager->fire('MARKDOWN_CONVERTED', $event);
        $this->manager->fire('POST_RENDER', $event);

        $errors = $this->errors();
        self::assertCount(2, $errors);
        foreach ($errors as $error) {
            self::assertStringContainsString('failed to rewrite content/ep1.md: content exploded', $error);
        }
        $event->armed = false;
        self::assertSame('<a href="/assets/ep1.mp3">x</a>', $event->renderedContent);
    }

    // Deploy: first-event offload

    public function testFirstUploadEventOffloadsMediaAndMarksItHandledAndEverythingElseNot(): void
    {
        $this->pendingDeploy();

        $page = $this->upload('index.html');
        $media = $this->upload('assets/ep1.mp3');

        self::assertFalse($page->handled);
        self::assertFalse($page->skipUpload);
        self::assertTrue($media->handled);
        self::assertFalse($media->skipUpload);
        self::assertSame('AAA', $this->store->body('site/assets/ep1.mp3'));
        self::assertFileDoesNotExist($this->source . '/assets/ep1.mp3');
        $saved = MediaManifest::load(
            $this->root . '/' . MediaManifest::FILENAME,
            new ManifestLocation('bucket', null, 'site'),
        );
        self::assertTrue($saved->has('assets/ep1.mp3'));
        self::assertContains(
            ['INFO', 'S3MediaOffload: 1 uploaded, 0 unchanged, 1 local files deleted, 0 kept'],
            $this->logs,
        );
        self::assertSame([], $this->errors());
    }

    public function testOffloadRunsExactlyOnceAcrossManyUploadEvents(): void
    {
        $this->pendingDeploy();

        $this->upload('index.html');
        $this->upload('assets/ep1.mp3');
        $this->upload('about/index.html');

        self::assertSame(
            ['put:site/assets/ep1.mp3', 'headSize:site/assets/ep1.mp3'],
            $this->store->calls(),
        );
        $summaries = array_filter($this->logs, static fn (array $log): bool => str_contains($log[1], 'uploaded,'));
        self::assertCount(1, $summaries);
    }

    public function testOffloadIsNotRetriedAfterTheFirstEventFailed(): void
    {
        $this->pendingDeploy();
        $this->built('assets/ep1.mp3', 'DIFFERENT-BUILD-OUTPUT');

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('differs from', $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
    }

    public function testPathsAlreadyInTheManifestAreHandledEvenWithNoLocalSource(): void
    {
        $this->manifest(['assets/old.mp3']);
        $this->built('index.html', 'x');
        $this->built('assets/old.mp3');
        $this->boot();
        $this->preLoop();

        $old = $this->upload('assets/old.mp3');
        $page = $this->upload('index.html');

        self::assertTrue($old->handled);
        self::assertFalse($page->handled);
        self::assertSame([], $this->store->calls());
    }

    public function testDerivativeMediaInTheBuildWithoutASourceIsNotHandled(): void
    {
        $this->built('theme/intro.mp3');
        $this->boot();
        $this->preLoop();

        $event = $this->upload('theme/intro.mp3');

        self::assertFalse($event->handled);
        self::assertSame([], $this->store->calls());
    }

    public function testUploadWithNothingToOffloadDoesNotCallS3OrLogASummary(): void
    {
        $this->manifest(['assets/old.mp3']);
        $this->built('index.html', 'x');
        $this->boot();
        $this->preLoop();

        $this->upload('index.html');

        self::assertSame([], $this->store->calls());
        self::assertSame([], $this->logs);
    }

    public function testOffloadedFilesAlreadyInTheManifestAreCountedUnchangedAndDeleted(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->store->seed('site/assets/ep1.mp3', 'AAA');
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->boot();
        $this->preLoop();

        $event = $this->upload('index.html');

        self::assertFalse($event->handled);
        self::assertNotContains('put:site/assets/ep1.mp3', $this->store->calls());
        self::assertFileDoesNotExist($this->source . '/assets/ep1.mp3');
        self::assertContains(
            ['INFO', 'S3MediaOffload: 0 uploaded, 1 unchanged, 1 local files deleted, 0 kept'],
            $this->logs,
        );
    }

    // Deploy: invariants

    public function testPromisedPathThatWasNeverOffloadedFailsTheDeploy(): void
    {
        $this->source('assets/lost.mp3');
        $this->built('index.html', 'x');
        $this->boot();
        $this->preLoop();
        $this->render('POST_RENDER', '<audio src="/assets/lost.mp3"></audio>');

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertSame(
                'S3MediaOffload: pages link to media that was not offloaded: assets/lost.mp3',
                $e->getMessage(),
            );
        }

        self::assertSame([], $this->store->calls());
    }

    public function testUnresolvedPathInNeitherManifestNorBuildFailsTheDeploy(): void
    {
        $this->built('index.html', 'x');
        $this->boot();
        $this->preLoop();
        $this->render('POST_RENDER', '<audio src="/assets/ghost.mp3"></audio>');

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('pages link to designated media that exists nowhere: assets/ghost.mp3');

        $this->upload('index.html');
    }

    public function testUnresolvedPathThatExistsInTheBuildRootIsNotAViolation(): void
    {
        $this->built('index.html', 'x');
        $this->built('assets/ghost.mp3');
        $this->boot();
        $this->preLoop();
        $this->render('POST_RENDER', '<audio src="/assets/ghost.mp3"></audio>');

        $event = $this->upload('index.html');

        self::assertFalse($event->handled);
    }

    public function testBothViolationsAreReportedTogether(): void
    {
        $this->source('assets/lost.mp3');
        $this->built('index.html', 'x');
        $this->boot();
        $this->preLoop();
        $this->render('POST_RENDER', '<a href="/assets/lost.mp3">a</a><a href="/assets/ghost.mp3">b</a>');

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage(
            'not offloaded: assets/lost.mp3; pages link to designated media that exists nowhere: assets/ghost.mp3'
        );

        $this->upload('index.html');
    }

    // Deploy: guards

    public function testRunNotDetectedAsADeployThrowsWhenOffloadableFilesAreInTheBuild(): void
    {
        $this->pendingDeploy(self::NOT_DEPLOY);

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('not detected as a site:upload deploy', $e->getMessage());
            self::assertStringContainsString('Run media:upload first', $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/ep1.mp3');
    }

    public function testRunNotDetectedAsADeployAlsoThrowsForFilesAlreadyInTheManifestWithALocalSource(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('Run media:upload first');

        $this->upload('index.html');
    }

    public function testRunNotDetectedAsADeployPassesWhenNothingOffloadableIsInTheBuild(): void
    {
        $this->manifest(['assets/old.mp3']);
        $this->built('index.html', 'x');
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();

        $page = $this->upload('index.html');
        $old = $this->upload('assets/old.mp3');

        self::assertFalse($page->handled);
        self::assertTrue($old->handled);
    }

    public function testBuildRootThatIsNotTheContainersOutputDirIsRejected(): void
    {
        $this->media('assets/ep1.mp3');
        mkdir($this->root . '/elsewhere', 0755, true);
        $this->write($this->root . '/elsewhere/index.html', 'x');
        $this->boot();
        $this->preLoop();

        try {
            $this->upload('index.html', $this->root . '/elsewhere/index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString("not this build's OUTPUT_DIR", $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
    }

    public function testBuildRootCannotBeDerivedWhenTheLocalPathDoesNotEndWithTheEventPath(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->boot();
        $this->preLoop();

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('cannot derive the build root');

        $this->upload('index.html', $this->build . '/other.html');
    }

    public function testOutputDirWithATrailingSlashStillMatchesTheDerivedBuildRoot(): void
    {
        $this->container->updateVariable('OUTPUT_DIR', $this->build . '/');
        $this->manifest(['assets/old.mp3']);
        $this->boot();
        $this->preLoop();

        $event = $this->upload('assets/old.mp3');

        self::assertTrue($event->handled);
    }

    // Deploy: dry run

    public function testDryRunMakesNoS3CallsAndNoWritesAndOnlySkipsTheUpload(): void
    {
        $this->pendingDeploy(self::DRY_RUN);

        $page = $this->upload('index.html');
        $media = $this->upload('assets/ep1.mp3');

        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/ep1.mp3');
        self::assertFileDoesNotExist($this->root . '/' . MediaManifest::FILENAME);
        self::assertFalse($page->skipUpload);
        self::assertFalse($page->handled);
        self::assertTrue($media->skipUpload);
        self::assertFalse($media->handled);
        self::assertSame([], $this->logs);
    }

    public function testDryRunPrintsOneWouldOffloadLineAndNoViolationForAFileItWouldOffload(): void
    {
        $this->pendingDeploy(self::DRY_RUN);

        $this->upload('index.html');
        $this->upload('assets/ep1.mp3');

        self::assertSame("  [DRY RUN] S3MediaOffload would offload: assets/ep1.mp3\n", $this->output->fetch());
    }

    public function testDryRunSkipsUploadForPathsAlreadyInTheManifestAndPrintsNothingForThem(): void
    {
        $this->manifest(['assets/old.mp3']);
        $this->built('assets/old.mp3');
        $this->built('index.html', 'x');
        $this->boot(self::DRY_RUN);
        $this->preLoop();

        $old = $this->upload('assets/old.mp3');
        $page = $this->upload('index.html');

        self::assertTrue($old->skipUpload);
        self::assertFalse($old->handled);
        self::assertFalse($page->skipUpload);
        self::assertSame('', $this->output->fetch());
    }

    public function testDryRunReportsInvariantViolationsInsteadOfThrowing(): void
    {
        $this->source('assets/lost.mp3');
        $this->built('index.html', 'x');
        $this->boot(self::DRY_RUN);
        $this->preLoop();
        $this->render('POST_RENDER', '<a href="/assets/lost.mp3">a</a><a href="/assets/ghost.mp3">b</a>');

        $event = $this->upload('index.html');

        $printed = $this->output->fetch();
        self::assertStringContainsString('pages link to media that was not offloaded: assets/lost.mp3', $printed);
        self::assertStringContainsString(
            'pages link to designated media that exists nowhere: assets/ghost.mp3',
            $printed,
        );
        self::assertFalse($event->handled);
        self::assertSame([], $this->store->calls());
    }

    public function testDryRunViolationLinesStripBidiControlsFromDecodedReferences(): void
    {
        $this->built('index.html', 'x');
        $this->boot(self::DRY_RUN);
        $this->preLoop();
        $this->render('POST_RENDER', '<a href="/assets/%E2%80%AEghost.mp3">b</a>');

        $this->upload('index.html');

        $printed = $this->output->fetch();
        self::assertStringContainsString('exists nowhere: assets/?ghost.mp3', $printed);
        self::assertStringNotContainsString("\u{202E}", $printed);
    }

    public function testDryRunStillRejectsAnInvalidConfiguration(): void
    {
        unset($_ENV['S3_BUCKET']);
        $this->built('index.html', 'x');
        $this->boot(self::DRY_RUN);
        $this->preLoop();

        $this->expectException(OffloadException::class);

        $this->upload();
    }

    public function testUnparseableDeployArgumentsFailTheDeployInsteadOfGuessingADryRun(): void
    {
        $this->pendingDeploy(['staticforge', 'site:upload', '--no-such-flag']);

        try {
            $this->upload('assets/ep1.mp3');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('refusing to guess whether this is a dry run', $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/ep1.mp3');
    }

    public function testARewriteListenerFailureDuringADeployStopsTheDeployAtTheFirstFile(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->boot(self::DEPLOY);
        $this->preLoop();
        $event = new ThrowingRenderEvent('POST_RENDER', 'content/ep1.md', '/ep1.html', [], '<a>x</a>');
        $event->armed = true;
        $this->manager->fire('POST_RENDER', $event);

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('could not be rewritten', $e->getMessage());
            self::assertStringContainsString('content/ep1.md', $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
    }

    public function testARewriteListenerFailureInANormalBuildIsLoggedAndRecordedForALaterDeployCheck(): void
    {
        $this->manifest(['assets/ep1.mp3']);
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->boot(self::NOT_DEPLOY);
        $this->preLoop();
        $event = new ThrowingRenderEvent('POST_RENDER', 'content/ep1.md', '/ep1.html', [], '<a>x</a>');
        $event->armed = true;
        $this->manager->fire('POST_RENDER', $event);

        self::assertCount(1, $this->errors());
        self::assertCount(1, $this->state->failures());
    }

    public function testControlCharactersAreStrippedFromTheMessageCoreWillPrint(): void
    {
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->store->failOn('put', "denied\e[31m\u{85} evil\u{202E}");
        $this->boot();
        $this->preLoop();

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('denied?[31m? evil?', $e->getMessage());
        }
    }

    public function testAConcurrentMediaOperationFailsTheOffloadBeforeAnythingIsSent(): void
    {
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->boot();
        $this->preLoop();
        $other = fopen($this->root . '/' . MediaManifest::FILENAME . '.lock', 'c');
        self::assertNotFalse($other);
        self::assertTrue(flock($other, LOCK_EX));

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('Another media operation is running', $e->getMessage());
        } finally {
            fclose($other);
        }

        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/ep1.mp3');
    }

    public function testAManifestChangedByAnotherOperationDuringTheRenderFailsTheDeployBeforeAnythingIsSent(): void
    {
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->boot();
        $this->preLoop();
        $this->manifest(['assets/other.mp3']);

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('changed while the site was rendering', $e->getMessage());
        }

        self::assertSame([], $this->store->calls());
        self::assertFileExists($this->source . '/assets/ep1.mp3');
    }

    // Deploy: error conversion

    public function testTypeErrorInsideTheOffloadIsConvertedToAnOffloadException(): void
    {
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $hooked = new HookedObjectStore($this->store);
        $hooked->beforePut = static function (): void {
            throw new \TypeError('argument must be of type string, null given');
        };
        $this->boot(self::DEPLOY, $hooked);
        $this->preLoop();

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('S3MediaOffload: argument must be of type string, null given', $e->getMessage());
            self::assertInstanceOf(\TypeError::class, $e->getPrevious());
        }

        self::assertFileExists($this->source . '/assets/ep1.mp3');
    }

    public function testOtherThrowablesFromTheOffloadAreWrappedWithTheOriginalAsPrevious(): void
    {
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $hooked = new HookedObjectStore($this->store);
        $hooked->beforePut = static function (): void {
            throw new \RuntimeException('socket closed');
        };
        $this->boot(self::DEPLOY, $hooked);
        $this->preLoop();

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('S3MediaOffload: socket closed', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }
    }

    public function testOffloadExceptionsPropagateUnchangedWithoutAnExtraPrefix(): void
    {
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->store->failOn('put', 'S3 said no');
        $this->boot();
        $this->preLoop();

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('S3 said no', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    public function testUploadFailureLeavesTheSourceAndTheManifestUntouched(): void
    {
        $this->media('assets/ep1.mp3');
        $this->built('index.html', 'x');
        $this->store->failOn('put');
        $this->boot();
        $this->preLoop();

        try {
            $this->upload('index.html');
            self::fail('Expected an OffloadException');
        } catch (OffloadException) {
        }

        self::assertFileExists($this->source . '/assets/ep1.mp3');
        self::assertFileDoesNotExist($this->root . '/' . MediaManifest::FILENAME);
        self::assertFalse($this->store->has('site/assets/ep1.mp3'));
    }
}
