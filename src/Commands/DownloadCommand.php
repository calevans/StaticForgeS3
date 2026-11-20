<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Commands;

use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Filesystem\AtomicFile;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Offload\ReadySetup;
use Calevans\StaticForgeS3\Offload\SiteSetup;
use Calevans\StaticForgeS3\Offload\SourceTree;
use EICC\StaticForge\Core\PathGuard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'media:download', description: 'Restore offloaded media from S3 into the source directory')]
final class DownloadCommand extends Command
{
    public function __construct(private readonly SiteSetup $setup)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::IS_ARRAY, 'Exact paths or directory prefixes (default: everything)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite existing local files');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $force = (bool) $input->getOption('force');
        if (!$force) {
            return $this->restore($input, $output, false);
        }

        // Replacing files can race a media:upload that is deleting them, so --force takes the manifest lock.
        try {
            return $this->setup->locked(fn (): int => $this->restore($input, $output, true));
        } catch (\Throwable $e) {
            $output->writeln('<error>' . Text::safe($e->getMessage()) . '</error>');

            return Command::FAILURE;
        }
    }

    private function restore(InputInterface $input, OutputInterface $output, bool $force): int
    {
        try {
            $ready = $this->setup->require();
            $selected = $this->select($ready->manifest, $input->getArgument('path'));
        } catch (\Throwable $e) {
            $output->writeln('<error>' . Text::safe($e->getMessage()) . '</error>');

            return Command::FAILURE;
        }

        $downloaded = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($selected as $path => $entry) {
            try {
                $destination = $this->destination($ready->source, $path);
                if (!$force && (file_exists($destination) || is_link($destination))) {
                    $output->writeln('  skipped ' . Text::safe($path) . ' (exists locally; use --force to overwrite)');
                    $skipped++;
                    continue;
                }
                if ($this->fetch($ready, $path, $entry, $destination, $force)) {
                    $output->writeln('  downloaded ' . Text::safe($path));
                    $downloaded++;
                } else {
                    $output->writeln('  skipped ' . Text::safe($path) . ' (appeared locally during the download)');
                    $skipped++;
                }
            } catch (\Throwable $e) {
                $output->writeln(sprintf(
                    '<error>  failed %s: %s</error>',
                    Text::safe($path),
                    Text::safe($e->getMessage()),
                ));
                $failed++;
            }
        }

        $output->writeln(sprintf('Done: %d downloaded, %d skipped, %d failed.', $downloaded, $skipped, $failed));

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return array<string, ManifestEntry>
     */
    private function select(MediaManifest $manifest, mixed $arguments): array
    {
        $arguments = is_array($arguments) ? $arguments : [];
        if ($arguments === []) {
            return $manifest->objects();
        }

        $objects = $manifest->objects();
        $selected = [];
        foreach ($arguments as $argument) {
            $raw = is_string($argument) ? $argument : '';
            $argument = rtrim(ltrim($raw, '/'), '/');
            if (!MediaManifest::isValidKey($argument)) {
                throw new OffloadException('Not a valid media path: ' . $raw);
            }

            $before = count($selected);
            foreach ($objects as $path => $entry) {
                $path = (string) $path;
                if ($path === $argument || str_starts_with($path, $argument . '/')) {
                    $selected[$path] = $entry;
                }
            }
            if (count($selected) === $before) {
                throw new OffloadException('Nothing in the manifest matches ' . $argument);
            }
        }
        ksort($selected, SORT_STRING);

        return $selected;
    }

    /**
     * Manifest keys are validated on load, but the destination is checked again so that nothing written here can
     * leave SOURCE_DIR, including through a symlinked directory that already exists.
     */
    private function destination(SourceTree $source, string $path): string
    {
        $destination = PathGuard::resolveInside($source->pathFor($path), $source->root());

        $ancestor = dirname($destination);
        while (!is_dir($ancestor)) {
            $ancestor = dirname($ancestor);
        }
        if (!$source->contains($ancestor)) {
            throw new OffloadException('the destination resolves outside the source directory');
        }

        return $destination;
    }

    /**
     * @return bool false when the destination appeared during the download and $force is off
     */
    private function fetch(
        ReadySetup $ready,
        string $path,
        ManifestEntry $entry,
        string $destination,
        bool $force,
    ): bool {
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new OffloadException('cannot create the directory ' . $directory);
        }

        $temp = AtomicFile::tempIn($directory, AtomicFile::DOWNLOAD_PREFIX);

        try {
            $this->setup->store($ready->bucket)->download($ready->offload->keyFor($path), $temp);

            clearstatcache(true, $temp);
            if (filesize($temp) !== $entry->size || hash_file('sha256', $temp) !== $entry->sha256) {
                throw new OffloadException('the downloaded file does not match the manifest size and sha256');
            }
            AtomicFile::flush($temp);
            if (!chmod($temp, 0644)) {
                throw new OffloadException('cannot set the permissions of the downloaded file');
            }

            return AtomicFile::publish($temp, $destination, $force);
        } finally {
            AtomicFile::discard($temp);
        }
    }
}
