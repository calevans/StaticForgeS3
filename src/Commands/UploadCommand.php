<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Commands;

use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Offload\OffloadOptions;
use Calevans\StaticForgeS3\Offload\OffloadReport;
use Calevans\StaticForgeS3\Offload\SiteRenderer;
use Calevans\StaticForgeS3\Offload\SiteSetup;
use EICC\Utils\Log;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'media:upload', description: 'Render the site and move designated media to S3')]
final class UploadCommand extends Command
{
    public function __construct(
        private readonly SiteSetup $setup,
        private readonly SiteRenderer $renderer,
        private readonly BuildState $state,
        private readonly Log $log,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('keep', null, InputOption::VALUE_NONE, 'Keep local source files after a verified upload')
            ->addOption(
                'replace',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Overwrite the S3 copy of this path with the changed local file (repeatable)'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $replace = $this->replacePaths($input->getOption('replace'));
            [$report, $missing] = $this->setup->locked(
                fn (): array => $this->offload($output, $replace, (bool) $input->getOption('keep'))
            );
        } catch (\Throwable $e) {
            $output->writeln('<error>' . Text::safe($e->getMessage()) . '</error>');

            return Command::FAILURE;
        }

        $this->print($report, $missing, $output);

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $replace
     * @return array{OffloadReport, list<string>} the report and the designated files missing from the build
     */
    private function offload(OutputInterface $output, array $replace, bool $keep): array
    {
        // Resolved before rendering: an unusable setup must fail without rendering or touching S3.
        $ready = $this->setup->require();

        $output->writeln('Rendering the site...');

        return $this->renderer->render(
            function (string $buildRoot) use ($ready, $replace, $keep): array {
                $offloadable = $ready->source->offloadableIn($buildRoot);
                $unknown = array_diff($replace, $offloadable);
                if ($unknown !== []) {
                    throw new OffloadException(
                        '--replace needs a local source file that reaches the build; not found: '
                        . implode(', ', $unknown)
                    );
                }

                $report = $this->setup->offloader($ready, $this->log)->offload(
                    $buildRoot,
                    $offloadable,
                    $ready->manifest,
                    $this->state->tagged(),
                    $this->state->durations(),
                    new OffloadOptions($keep, $replace),
                );
                $missing = array_values(array_filter(
                    $ready->source->designatedSources(),
                    static fn (string $path): bool => !is_file($buildRoot . '/' . $path),
                ));

                return [$report, $missing];
            }
        );
    }

    /**
     * @return list<string>
     */
    private function replacePaths(mixed $values): array
    {
        $paths = [];
        foreach (is_array($values) ? $values : [] as $value) {
            $path = ltrim(is_string($value) ? $value : '', '/');
            if (!MediaManifest::isValidKey($path)) {
                throw new OffloadException('--replace is not a valid media path: ' . (is_string($value) ? $value : ''));
            }
            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param list<string> $missing designated source files that did not reach the build output
     */
    private function print(OffloadReport $report, array $missing, OutputInterface $output): void
    {
        foreach ($report->uploaded as $path) {
            $output->writeln('  uploaded   ' . Text::safe($path));
        }
        foreach ($report->unchanged as $path) {
            $output->writeln('  unchanged  ' . Text::safe($path));
        }
        foreach ($report->deleted as $path) {
            $output->writeln('  removed local copy of ' . Text::safe($path));
        }
        foreach ($report->kept as $path => $reason) {
            $output->writeln(sprintf('  kept local copy of %s (%s)', Text::safe((string) $path), Text::safe($reason)));
        }
        foreach ($missing as $path) {
            $output->writeln('  <comment>not in the build, not offloaded: ' . Text::safe($path) . '</comment>');
        }

        $output->writeln(sprintf(
            'Done: %d uploaded, %d unchanged, %d local copies removed, %d kept, %d designated files not in the build.',
            count($report->uploaded),
            count($report->unchanged),
            count($report->deleted),
            count($report->kept),
            count($missing),
        ));
    }
}
