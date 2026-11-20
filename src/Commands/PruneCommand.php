<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Commands;

use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Offload\SiteSetup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'media:prune', description: 'Delete the objects listed under "retired" in the manifest from S3')]
final class PruneCommand extends Command
{
    public function __construct(private readonly SiteSetup $setup)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Delete the objects instead of only listing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $force = (bool) $input->getOption('force');

            return $force
                ? $this->setup->locked(fn (): int => $this->prune($output, true))
                : $this->prune($output, false);
        } catch (\Throwable $e) {
            $output->writeln('<error>' . Text::safe($e->getMessage()) . '</error>');

            return Command::FAILURE;
        }
    }

    private function prune(OutputInterface $output, bool $force): int
    {
        $ready = $this->setup->require();
        $retired = $ready->manifest->retired();
        if ($retired === []) {
            $output->writeln('Nothing to prune: no paths are listed under "retired".');

            return Command::SUCCESS;
        }

        $output->writeln(
            'Location: ' . Text::safe(ManifestLocation::fromConfig($ready->bucket, $ready->offload)->describe())
        );

        // A hand-edited manifest must not be able to aim a delete at objects this site never offloaded.
        $notMedia = array_values(array_filter(
            $retired,
            static fn (string $path): bool => !$ready->offload->isDesignated($path),
        ));
        if ($notMedia !== []) {
            throw new OffloadException(
                'Refusing to prune: these retired paths are not designated media extensions: '
                . implode(', ', $notMedia)
            );
        }

        $keys = [];
        foreach ($retired as $path) {
            $keys[$ready->offload->keyFor($path)] = $path;
        }

        if (!$force) {
            foreach ($keys as $key => $path) {
                $output->writeln('  would delete ' . Text::safe((string) $key));
            }
            $output->writeln(sprintf(
                '%d object(s) would be deleted. Run again with --force to delete.',
                count($keys),
            ));

            return Command::SUCCESS;
        }

        $failures = $this->setup->store($ready->bucket)->delete(array_map(strval(...), array_keys($keys)));

        $deleted = 0;
        foreach ($keys as $key => $path) {
            if (array_key_exists($key, $failures)) {
                continue;
            }
            $ready->manifest->purgeRetired($path);
            $output->writeln('  deleted ' . Text::safe((string) $key));
            $deleted++;
        }
        if ($deleted > 0) {
            $ready->manifest->save();
        }

        foreach ($failures as $key => $reason) {
            $output->writeln(sprintf(
                '<error>  failed  %s: %s</error>',
                Text::safe((string) $key),
                Text::safe($reason),
            ));
        }

        $output->writeln(sprintf('Done: %d deleted, %d failed.', $deleted, count($failures)));

        return $failures === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
