<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Console;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;

/**
 * The only class that reads argv. Core has no console event dispatcher, so this is the one way to learn
 * whether the current process is a site:upload run and whether it is a dry run.
 */
final class InvocationContext
{
    private const DEPLOY_COMMAND = 'site:upload';

    private ?Application $application = null;

    /** @var array{deploy: bool, dryRun: bool|null}|null */
    private ?array $detected = null;

    /**
     * @param list<string>|null $argv null reads $_SERVER['argv']
     */
    public function __construct(private readonly ?array $argv = null)
    {
    }

    public function attach(Application $application): void
    {
        $this->application = $application;
        $this->detected = null;
    }

    public function isDeploy(): bool
    {
        return $this->detect()['deploy'];
    }

    /**
     * @throws OffloadException when this is a site:upload run whose options cannot be parsed
     */
    public function isDryRun(): bool
    {
        return $this->detect()['dryRun']
            ?? throw new OffloadException(
                'S3MediaOffload: cannot parse site:upload options; refusing to guess whether this is a dry run.'
            );
    }

    /**
     * @return array{deploy: bool, dryRun: bool|null}
     */
    private function detect(): array
    {
        return $this->detected ??= $this->compute();
    }

    /**
     * @return array{deploy: bool, dryRun: bool|null}
     */
    private function compute(): array
    {
        $notDeploy = ['deploy' => false, 'dryRun' => false];
        if ($this->application === null) {
            return $notDeploy;
        }

        $argv = $this->argv ?? $_SERVER['argv'] ?? [];
        if (!is_array($argv)) {
            return $notDeploy;
        }
        $argv = array_values(array_map(strval(...), array_filter($argv, is_scalar(...))));

        try {
            $name = (new ArgvInput($argv))->getFirstArgument();
            $command = $name === null ? null : $this->application->find($name);
        } catch (\Throwable) {
            return $notDeploy;
        }

        if ($command === null || $command->getName() !== self::DEPLOY_COMMAND) {
            return $notDeploy;
        }

        // dryRun stays null when the options cannot be parsed: guessing either way could upload or hold back wrongly.
        try {
            $input = new ArgvInput($argv);
            $input->bind(self::mergedDefinition($this->application->getDefinition(), $command->getDefinition()));

            return [
                'deploy' => true,
                'dryRun' => (bool) $input->getOption('test') || (bool) $input->getOption('dry-run'),
            ];
        } catch (\Throwable) {
            return ['deploy' => true, 'dryRun' => null];
        }
    }

    /**
     * Same result as Command::mergeApplicationDefinition(), without calling its @internal API. Once
     * Application::run() has started the command, its definition already holds the application's arguments and
     * options, and adding them a second time throws; so only what is missing is added.
     */
    private static function mergedDefinition(InputDefinition $application, InputDefinition $command): InputDefinition
    {
        $definition = new InputDefinition();
        $definition->setArguments($application->getArguments());
        foreach ($command->getArguments() as $argument) {
            if (!$definition->hasArgument($argument->getName())) {
                $definition->addArgument($argument);
            }
        }

        $definition->setOptions($command->getOptions());
        foreach ($application->getOptions() as $option) {
            if (!$definition->hasOption($option->getName())) {
                $definition->addOption($option);
            }
        }

        return $definition;
    }
}
