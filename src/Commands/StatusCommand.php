<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Commands;

use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Filesystem\AtomicFile;
use Calevans\StaticForgeS3\Offload\SiteSetup;
use Calevans\StaticForgeS3\Offload\SourceTree;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'media:status', description: 'Compare local media, the manifest and the S3 bucket (read-only)')]
final class StatusCommand extends Command
{
    public function __construct(private readonly SiteSetup $setup)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $ready = $this->setup->require();
            $config = $ready->offload;
            $manifest = $ready->manifest;
            $source = $ready->source;

            $prefix = $config->prefix === '' ? '' : $config->prefix . '/';
            $remote = [];
            foreach ($this->setup->store($ready->bucket)->list($prefix) as $key => $size) {
                $remote[(string) $key] = $size;
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>' . Text::safe($e->getMessage()) . '</error>');

            return Command::FAILURE;
        }

        $retired = array_flip($manifest->retired());

        $notUploaded = array_values(array_filter(
            $source->designatedSources(),
            static fn (string $path): bool => !$manifest->has($path),
        ));
        $this->section($output, 'Designated local files not yet in S3', $notUploaded);

        $objects = $manifest->objects();
        $total = 0;
        $withSource = [];
        $missing = [];
        foreach ($objects as $path => $entry) {
            $path = (string) $path;
            $total += $entry->size;
            if ($source->isOffloadable($path)) {
                $withSource[] = $path;
            }
            if (!array_key_exists($config->keyFor($path), $remote)) {
                $missing[] = $path;
            }
        }
        $output->writeln(sprintf(
            'In S3 per the manifest: %d object(s), %s',
            count($objects),
            number_format($total) . ' bytes',
        ));
        $this->section($output, 'Of those, still present locally', $withSource);
        $this->section($output, '<error>Missing from the bucket (broken links on the live site)</error>', $missing);

        $unknown = [];
        $stillThere = [];
        foreach (array_keys($remote) as $key) {
            $key = (string) $key;
            $path = substr($key, strlen($prefix));
            if ($manifest->has($path)) {
                continue;
            }
            if (isset($retired[$path])) {
                $stillThere[] = $path;
            } elseif ($config->isDesignated($path)) {
                $unknown[] = $path;
            }
        }
        $this->section($output, 'In the bucket but not in the manifest (information only)', $unknown);
        $this->section($output, 'Retired but still in the bucket (run media:prune)', $stillThere);

        $this->section($output, 'Leftover temporary files (safe to delete)', $this->leftovers($source));

        if ($missing !== []) {
            $output->writeln(sprintf('<error>Status: %d object(s) missing from the bucket.</error>', count($missing)));

            return Command::FAILURE;
        }

        $output->writeln('Status: OK.');

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function leftovers(SourceTree $source): array
    {
        return [
            ...AtomicFile::leftovers($source->root(), true),
            ...AtomicFile::leftovers($this->setup->variable('app_root'), false),
        ];
    }

    /**
     * @param list<string> $paths
     */
    private function section(OutputInterface $output, string $title, array $paths): void
    {
        $output->writeln(sprintf('%s: %d', $title, count($paths)));
        foreach ($paths as $path) {
            $output->writeln('  ' . Text::safe($path));
        }
    }
}
