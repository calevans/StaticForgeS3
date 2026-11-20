<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Support;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A console Application holding a stub site:upload whose options mirror core's UploadSiteCommand.
 */
final class DeployApplication
{
    public static function create(): Application
    {
        $application = new Application('test');
        $application->setAutoExit(false);

        $application->addCommand(new class ('site:upload') extends Command {
            protected function configure(): void
            {
                $this
                    ->addOption('input', null, InputOption::VALUE_REQUIRED)
                    ->addOption('test', null, InputOption::VALUE_NONE)
                    ->addOption('dry-run', null, InputOption::VALUE_NONE)
                    ->addOption('no-delete', null, InputOption::VALUE_NONE)
                    ->addOption('force-delete', null, InputOption::VALUE_NONE)
                    ->addOption('url', null, InputOption::VALUE_REQUIRED);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return Command::SUCCESS;
            }
        });

        $application->addCommand(new class ('site:render') extends Command {
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return Command::SUCCESS;
            }
        });

        return $application;
    }
}
