<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Console\InvocationContext;
use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use EICC\StaticForge\Core\Events\UploadCheckFileEvent;
use EICC\Utils\Log;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What happens during site:upload: offload everything before the first file is sent, refuse to publish pages
 * that point at media which is not in S3, and keep core from sending offloaded files to the web server.
 * Nothing here is caught and logged: a deploy that cannot offload must fail.
 */
final class DeployGate
{
    private bool $prepared = false;
    private ?string $problem = null;
    private ?ReadySetup $ready = null;
    private bool $checked = false;
    private bool $dryRun = false;

    public function __construct(
        private readonly SiteSetup $setup,
        private readonly BuildState $state,
        private readonly InvocationContext $invocation,
        private readonly Log $log,
        private ?OutputInterface $output = null,
    ) {
    }

    public function reset(): void
    {
        $this->prepared = false;
        $this->problem = null;
        $this->ready = null;
        $this->checked = false;
        $this->dryRun = false;
    }

    /**
     * @param ReadySetup|null $ready null for an unconfigured site, which makes the gate inert
     */
    public function arm(?ReadySetup $ready): void
    {
        $this->prepared = true;
        $this->ready = $ready;
    }

    public function fail(string $problem): void
    {
        $this->prepared = true;
        $this->problem = $problem;
    }

    /**
     * @throws OffloadException
     */
    public function check(UploadCheckFileEvent $event): void
    {
        if (!$this->prepared) {
            throw new OffloadException('S3MediaOffload: the build did not initialise; refusing to upload');
        }

        if ($this->problem === null && $this->ready === null) {
            return;
        }

        if (!$this->checked) {
            $this->checked = true;
            $this->offloadBeforeFirstUpload($event);
        }

        $ready = $this->ready;
        $path = strtr($event->path, DIRECTORY_SEPARATOR, '/');
        if ($ready === null || !($ready->manifest->has($path) || $ready->source->isOffloadable($path))) {
            return;
        }

        if ($this->dryRun) {
            $event->skipUpload = true;
        } else {
            $event->handled = true;
        }
    }

    /**
     * The deploy's manifest was loaded at PRE_LOOP, before the lock could be taken (core has no hook that brackets
     * a whole deploy). Saving it after another media operation changed the file would drop that operation's
     * entries, leaving objects in S3 that nothing records.
     */
    private function assertManifestUnchangedSinceRender(MediaManifest $rendered): void
    {
        $current = $this->setup->require()->manifest;
        if (
            self::snapshot($current) !== self::snapshot($rendered)
            || $current->retired() !== $rendered->retired()
        ) {
            throw new OffloadException(sprintf(
                'S3MediaOffload: %s changed while the site was rendering. Run site:upload again.',
                MediaManifest::FILENAME,
            ));
        }
    }

    /**
     * @return array<string, array<string, int|string>>
     */
    private static function snapshot(MediaManifest $manifest): array
    {
        return array_map(static fn (ManifestEntry $entry): array => $entry->toArray(), $manifest->objects());
    }

    private function offloadBeforeFirstUpload(UploadCheckFileEvent $event): void
    {
        $root = $this->buildRoot($event);

        $ready = $this->ready;
        if ($this->problem !== null || $ready === null) {
            throw new OffloadException("S3MediaOffload: {$this->problem}");
        }

        $failures = $this->state->failures();
        if ($failures !== []) {
            throw new OffloadException(
                'S3MediaOffload: media references could not be rewritten, so pages may link to local media: '
                . implode('; ', $failures)
            );
        }

        $offloadable = $ready->source->offloadableIn($root);
        if ($offloadable !== [] && !$this->invocation->isDeploy()) {
            throw new OffloadException(
                'S3MediaOffload: this run was not detected as a site:upload deploy, so pages were rendered with '
                . 'local media URLs. Run media:upload first.'
            );
        }

        $this->dryRun = $this->invocation->isDryRun();
        $pending = array_values(array_filter(
            $offloadable,
            static fn (string $path): bool => !$ready->manifest->has($path),
        ));

        if ($this->dryRun) {
            foreach ($pending as $path) {
                $this->output()->writeln('  [DRY RUN] S3MediaOffload would offload: ' . Text::safe($path));
            }
            foreach ($this->invariantViolations($ready, $root, $pending) as $violation) {
                $this->output()->writeln('  <error>' . Text::safe($violation) . '</error>');
            }

            return;
        }

        if ($offloadable !== []) {
            $report = $this->setup->locked(function () use ($ready, $root, $offloadable): OffloadReport {
                $this->assertManifestUnchangedSinceRender($ready->manifest);

                return $this->setup->offloader($ready, $this->log)->offload(
                    $root,
                    $offloadable,
                    $ready->manifest,
                    $this->state->tagged(),
                    $this->state->durations(),
                    new OffloadOptions(),
                );
            });
            $this->log->log('INFO', sprintf(
                'S3MediaOffload: %d uploaded, %d unchanged, %d local files deleted, %d kept',
                count($report->uploaded),
                count($report->unchanged),
                count($report->deleted),
                count($report->kept),
            ));
        }

        $violations = $this->invariantViolations($ready, $root, []);
        if ($violations !== []) {
            throw new OffloadException('S3MediaOffload: ' . implode('; ', $violations));
        }
    }

    /**
     * The build root is not given to us, so derive it from one event and refuse to trust it unless it is the
     * OUTPUT_DIR that this build rendered into.
     */
    private function buildRoot(UploadCheckFileEvent $event): string
    {
        $suffix = DIRECTORY_SEPARATOR . $event->path;
        if (!str_ends_with($event->localPath, $suffix)) {
            throw new OffloadException('S3MediaOffload: cannot derive the build root from the upload event');
        }

        $root = substr($event->localPath, 0, -strlen($suffix));
        if (rtrim($root, '/\\') !== $this->setup->variable('OUTPUT_DIR')) {
            throw new OffloadException('S3MediaOffload: the upload directory is not this build\'s OUTPUT_DIR');
        }

        return $root;
    }

    /**
     * @param list<string> $pending promised paths that are about to be offloaded (dry run only)
     * @return list<string>
     */
    private function invariantViolations(ReadySetup $ready, string $root, array $pending): array
    {
        $promised = array_filter(
            $this->state->promised(),
            static fn (string $path): bool => !$ready->manifest->has($path) && !in_array($path, $pending, true),
        );
        $unresolved = array_filter(
            $this->state->unresolved(),
            static fn (string $path): bool => !$ready->manifest->has($path) && !is_file($root . '/' . $path),
        );

        $violations = [];
        if ($promised !== []) {
            $violations[] = 'pages link to media that was not offloaded: ' . implode(', ', $promised);
        }
        if ($unresolved !== []) {
            $violations[] = 'pages link to designated media that exists nowhere: ' . implode(', ', $unresolved);
        }

        return $violations;
    }

    private function output(): OutputInterface
    {
        return $this->output ??= new ConsoleOutput();
    }
}
