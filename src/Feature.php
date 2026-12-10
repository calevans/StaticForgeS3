<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3;

use Calevans\Gallery\Events\CollectImagesEvent;
use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Build\GalleryImages;
use Calevans\StaticForgeS3\Build\MediaResolver;
use Calevans\StaticForgeS3\Build\PodcastFrontmatter;
use Calevans\StaticForgeS3\Build\ReferenceRewriter;
use Calevans\StaticForgeS3\Commands\DownloadCommand;
use Calevans\StaticForgeS3\Commands\PruneCommand;
use Calevans\StaticForgeS3\Commands\StatusCommand;
use Calevans\StaticForgeS3\Commands\UploadCommand;
use Calevans\StaticForgeS3\Console\InvocationContext;
use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Offload\DeployGate;
use Calevans\StaticForgeS3\Offload\ReadySetup;
use Calevans\StaticForgeS3\Offload\SiteSetup;
use Calevans\StaticForgeS3\Offload\TempSiteRender;
use EICC\StaticForge\Core\BaseFeature;
use EICC\StaticForge\Core\ConfigurableFeatureInterface;
use EICC\StaticForge\Core\Events\ConsoleInitEvent;
use EICC\StaticForge\Core\Events\Event;
use EICC\StaticForge\Core\Events\EventListener;
use EICC\StaticForge\Core\Events\RenderEvent;
use EICC\StaticForge\Core\Events\UploadCheckFileEvent;
use EICC\StaticForge\Core\EventManager;
use EICC\StaticForge\Core\FeatureInterface;
use EICC\Utils\Container;
use EICC\Utils\Log;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Registration only wires #[EventListener] attributes: FeatureManager::loadFeatures() runs on every CLI call,
 * including `staticforge list`. The S3 client is built on the first real upload, never here.
 */
final class Feature extends BaseFeature implements FeatureInterface, ConfigurableFeatureInterface
{
    protected string $name = 'S3MediaOffload';

    private readonly DeployGate $gate;
    private ?ReferenceRewriter $rewriter = null;
    private ?PodcastFrontmatter $frontmatter = null;
    private ?GalleryImages $gallery = null;

    /** @var array<string, true> pages whose rewrite already failed this build */
    private array $failedPages = [];

    /**
     * @param OutputInterface|null $output stdout by default; receives the dry-run report lines
     */
    public function __construct(
        Container $container,
        private readonly Log $logger,
        private readonly SiteSetup $setup,
        private readonly BuildState $state,
        private readonly InvocationContext $invocation,
        ?OutputInterface $output = null,
    ) {
        // $container is inherited (non-readonly) from BaseFeature.
        $this->container = $container;
        $this->gate = new DeployGate($setup, $state, $invocation, $logger, $output);
    }

    public function register(EventManager $eventManager): void
    {
        parent::register($eventManager);
    }

    #[EventListener('CONSOLE_INIT', priority: 100)]
    public function registerCommands(ConsoleInitEvent $event): void
    {
        try {
            $this->invocation->attach($event->application);
            $renderer = new TempSiteRender($this->container);
            foreach (
                [
                    new UploadCommand($this->setup, $renderer, $this->state, $this->logger),
                    new DownloadCommand($this->setup),
                    new StatusCommand($this->setup),
                    new PruneCommand($this->setup),
                ] as $command
            ) {
                $event->application->addCommand($command);
            }
        } catch (Throwable $e) {
            $this->logger->log('ERROR', "S3MediaOffload: failed to register commands: {$e->getMessage()}");
        }
    }

    /**
     * The base URL and OUTPUT_DIR are read here and never earlier: site:upload swaps both after CONSOLE_INIT.
     * A configuration problem leaves the build inert (nothing is installed) and fails the deploy at its first file.
     */
    #[EventListener('PRE_LOOP', priority: 100)]
    public function handlePreLoop(Event $event): void
    {
        try {
            $this->prepare();
        } catch (OffloadException $e) {
            $this->gate->fail($e->getMessage());
            $this->logger->log(
                'ERROR',
                "S3MediaOffload: {$e->getMessage()}; media references will not be rewritten"
            );
        } catch (Throwable $e) {
            $this->logger->log('ERROR', "S3MediaOffload: failed to prepare the build: {$e->getMessage()}");
        }
    }

    /**
     * Priority 40, before the podcast package (50): an evicted episode must look like a remote URL by then.
     */
    #[EventListener('PRE_RENDER', priority: 40)]
    public function handlePreRenderEvicted(RenderEvent $event): void
    {
        try {
            $this->frontmatter?->fillEvicted($event);
        } catch (Throwable $e) {
            $this->rewriteFailed("failed to prepare media for {$event->filePath}: {$e->getMessage()}");
        }
    }

    /**
     * Priority 60, after the podcast package (50), so its generated audio_url and tagged files are visible.
     */
    #[EventListener('PRE_RENDER', priority: 60)]
    public function handlePreRender(RenderEvent $event): void
    {
        try {
            $this->frontmatter?->rewriteAndCapture($event);
        } catch (Throwable $e) {
            $this->rewriteFailed("failed to rewrite metadata for {$event->filePath}: {$e->getMessage()}");
        }
    }

    /**
     * Priority 100: before the podcast package captures show notes at 900.
     */
    #[EventListener('MARKDOWN_CONVERTED', priority: 100)]
    public function handleMarkdownConverted(RenderEvent $event): void
    {
        $this->rewriteContent($event);
    }

    /**
     * Priority 90: before the feed and search collectors (100-120) and ResponsiveImages (150).
     */
    #[EventListener('POST_RENDER', priority: 90)]
    public function handlePostRender(RenderEvent $event): void
    {
        $this->rewriteContent($event);
    }

    /**
     * Priority 999, the top of core's documented 0-999 range: features that inject markup after the first
     * pass (a popup at 100, say) would otherwise publish local links to deleted files. Rewriting is
     * idempotent, so the second pass only touches what was added since the first.
     */
    #[EventListener('POST_RENDER', priority: 999)]
    public function handlePostRenderLate(RenderEvent $event): void
    {
        // A page whose rewrite already failed is recorded and will stop a deploy; logging it again adds nothing.
        if (!isset($this->failedPages[$event->filePath])) {
            $this->rewriteContent($event, quiet: true);
        }
    }

    /**
     * Not typed as CollectImagesEvent: the gallery package is optional, and instanceof on an absent class is false.
     * The event name is a literal, not the gallery constant, because attribute arguments are evaluated at registration.
     */
    #[EventListener('GALLERY_COLLECT_IMAGES', priority: 100)]
    public function handleGalleryCollectImages(Event $event): void
    {
        if (!$event instanceof CollectImagesEvent) {
            return;
        }

        try {
            $this->gallery?->addOffloaded($event);
        } catch (Throwable $e) {
            $this->rewriteFailed(
                "failed to list offloaded gallery images for {$event->galleryPath}: {$e->getMessage()}"
            );
        }
    }

    /**
     * Deliberately not wrapped in catch-and-log: a deploy that cannot offload must fail, not publish pages
     * that point at media which is not in S3. Core catches \Exception, so everything is surfaced as one.
     */
    #[EventListener('UPLOAD_CHECK_FILE', priority: 100)]
    public function handleUploadCheckFile(UploadCheckFileEvent $event): void
    {
        try {
            $this->gate->check($event);
        } catch (Throwable $e) {
            // Messages can carry bucket or manifest content; core prints them to the terminal as they are.
            $message = Text::plain($e->getMessage());

            if ($e instanceof OffloadException) {
                throw new OffloadException($message, 0, $e->getPrevious());
            }

            throw new OffloadException("S3MediaOffload: {$message}", 0, $e);
        }
    }

    public function getRequiredConfig(): array
    {
        return ['s3_offload.extensions'];
    }

    public function getRequiredEnv(): array
    {
        return ['S3_BUCKET'];
    }

    public function getConfigHelp(string $key): ?string
    {
        if ($key !== 's3_offload.extensions') {
            return null;
        }

        return <<<'YAML'
s3_offload:
  # File extensions to keep in S3 instead of on the web server. Case-insensitive, no dot.
  extensions: [mp3, mp4]

  # Optional. Base URL visitors use (CDN or custom domain). Defaults to the bucket URL.
  public_url: "https://media.example.com"

  # Optional. Key prefix inside the bucket, for buckets shared between sites.
  prefix: "my-site"

  # Optional. Canned ACL sent with each upload (e.g. public-read). Omit for buckets with ACLs disabled.
  acl: ~
YAML;
    }

    private function rewriteContent(RenderEvent $event, bool $quiet = false): void
    {
        try {
            if ($this->rewriter !== null && $event->renderedContent !== null) {
                $event->renderedContent = $this->rewriter->rewriteHtml($event->renderedContent, $quiet);
            }
        } catch (Throwable $e) {
            $this->failedPages[$event->filePath] = true;
            $this->rewriteFailed("failed to rewrite {$event->filePath}: {$e->getMessage()}");
        }
    }

    /**
     * Always recorded: a build logs and carries on, and DeployGate refuses to upload when it finds a failure.
     */
    private function rewriteFailed(string $message): void
    {
        $this->logger->log('ERROR', "S3MediaOffload: {$message}");
        $this->state->recordFailure($message);
    }

    private function prepare(): void
    {
        $this->gate->reset();
        $this->state->reset();
        $this->rewriter = $this->frontmatter = $this->gallery = null;
        $this->failedPages = [];

        $ready = $this->setup->resolve();
        if ($ready !== null) {
            $this->install($ready);
        }
        $this->gate->arm($ready);
    }

    private function install(ReadySetup $ready): void
    {
        $resolver = new MediaResolver(
            $ready->source->root(),
            $ready->manifest,
            $ready->offload,
            $this->invocation->isDeploy(),
            $this->state,
            $this->logger,
        );
        $baseUrls = array_values(array_filter(
            [$this->container->getVariable('SITE_BASE_URL'), $_ENV['SITE_BASE_URL'] ?? null],
            static fn (mixed $url): bool => is_string($url) && $url !== '',
        ));
        $rewriter = new ReferenceRewriter($resolver, $baseUrls, $ready->offload->publicUrl);

        $this->frontmatter = new PodcastFrontmatter($rewriter, $ready->manifest, $ready->source, $this->state);
        $this->gallery = new GalleryImages($ready->manifest);
        $this->rewriter = $rewriter;
    }
}
