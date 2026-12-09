<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Console;

use Calevans\StaticForgeS3\Console\InvocationContext;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Tests\Support\DeployApplication;
use Calevans\StaticForgeS3\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\NullOutput;

final class InvocationContextTest extends TestCase
{
    /** @var mixed */
    private mixed $originalArgv;
    private bool $hadArgv;

    protected function setUp(): void
    {
        $this->hadArgv = array_key_exists('argv', $_SERVER);
        $this->originalArgv = $_SERVER['argv'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->hadArgv) {
            $_SERVER['argv'] = $this->originalArgv;
        } else {
            unset($_SERVER['argv']);
        }
    }

    /**
     * @param list<string> $argv
     */
    private function context(array $argv, ?Application $application = null): InvocationContext
    {
        $context = new InvocationContext($argv);
        $context->attach($application ?? DeployApplication::create());

        return $context;
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function deployInvocations(): array
    {
        return [
            'full name' => [['staticforge', 'site:upload']],
            'abbreviated command part' => [['staticforge', 'site:up']],
            'abbreviated namespace and command' => [['staticforge', 's:u']],
        ];
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('deployInvocations')]
    public function testIsDeployRecognisesFullNameAndAbbreviations(array $argv): void
    {
        $context = $this->context($argv);

        self::assertTrue($context->isDeploy());
        self::assertFalse($context->isDryRun());
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function dryRunInvocations(): array
    {
        return [
            '--test after command' => [['staticforge', 'site:upload', '--test']],
            '--dry-run after command' => [['staticforge', 'site:upload', '--dry-run']],
            '--test before command' => [['staticforge', '--test', 'site:upload']],
            '--dry-run before command' => [['staticforge', '--dry-run', 'site:upload']],
            '--test with abbreviation' => [['staticforge', '--test', 's:u']],
            '--test among other options' => [
                ['staticforge', 'site:upload', '--no-delete', '--url=https://x.test', '--test'],
            ],
        ];
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('dryRunInvocations')]
    public function testIsDryRunDetectsTestAndDryRunFlagsBeforeAndAfterTheCommand(array $argv): void
    {
        $context = $this->context($argv);

        self::assertTrue($context->isDeploy());
        self::assertTrue($context->isDryRun());
    }

    public function testIsDryRunIsFalseWhenOtherOptionsAreGiven(): void
    {
        $context = $this->context(['staticforge', 'site:upload', '--no-delete', '--force-delete']);

        self::assertTrue($context->isDeploy());
        self::assertFalse($context->isDryRun());
    }

    /**
     * The deploy hook asks while site:upload is executing, after Application::run() has already merged the
     * application definition into the command's own.
     *
     * @param list<string> $argv
     */
    #[DataProvider('dryRunInvocations')]
    public function testIsDryRunWorksWhileSiteUploadIsRunning(array $argv): void
    {
        $answers = $this->askFromInsideSiteUpload($argv);

        self::assertSame(['deploy' => true, 'dryRun' => true], $answers);
    }

    public function testIsDryRunIsFalseWhileARealSiteUploadIsRunning(): void
    {
        $answers = $this->askFromInsideSiteUpload(['staticforge', 'site:upload', '--no-delete']);

        self::assertSame(['deploy' => true, 'dryRun' => false], $answers);
    }

    /**
     * @param list<string> $argv
     * @return array{deploy: bool, dryRun: bool}|null
     */
    private function askFromInsideSiteUpload(array $argv): ?array
    {
        $application = DeployApplication::create();
        $application->setCatchExceptions(false);
        $context = $this->context($argv, $application);
        $answers = null;
        $application->find('site:upload')->setCode(
            static function () use ($context, &$answers): int {
                $answers = ['deploy' => $context->isDeploy(), 'dryRun' => $context->isDryRun()];

                return 0;
            }
        );

        $application->run(new ArgvInput($argv), new NullOutput());

        return $answers;
    }

    public function testIsDeployIsFalseForUnknownCommand(): void
    {
        $context = $this->context(['staticforge', 'bogus:thing', '--test']);

        self::assertFalse($context->isDeploy());
        self::assertFalse($context->isDryRun());
    }

    public function testIsDeployIsFalseForAnotherRegisteredCommand(): void
    {
        $context = $this->context(['staticforge', 'site:render', '--test']);

        self::assertFalse($context->isDeploy());
        self::assertFalse($context->isDryRun());
    }

    public function testIsDeployIsFalseForAnAmbiguousAbbreviation(): void
    {
        $context = $this->context(['staticforge', 'site:']);

        self::assertFalse($context->isDeploy());
        self::assertFalse($context->isDryRun());
    }

    public function testIsDeployIsFalseWithNoArguments(): void
    {
        $context = $this->context(['staticforge']);

        self::assertFalse($context->isDeploy());
        self::assertFalse($context->isDryRun());
    }

    public function testIsDeployIsFalseWithOnlyOptions(): void
    {
        $context = $this->context(['staticforge', '--test']);

        self::assertFalse($context->isDeploy());
        self::assertFalse($context->isDryRun());
    }

    public function testIsDeployIsFalseBeforeAnApplicationIsAttached(): void
    {
        $context = new InvocationContext(['staticforge', 'site:upload']);

        self::assertFalse($context->isDeploy());
        self::assertFalse($context->isDryRun());
    }

    public function testIsDryRunThrowsWhenTheOptionsCannotBeParsed(): void
    {
        $context = $this->context(['staticforge', 'site:upload', '--no-such-option']);

        self::assertTrue($context->isDeploy());
        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage(
            'S3MediaOffload: cannot parse site:upload options; refusing to guess whether this is a dry run.'
        );

        $context->isDryRun();
    }

    public function testIsDryRunThrowsWhenAnOptionValueIsMissing(): void
    {
        $context = $this->context(['staticforge', 'site:upload', '--url']);

        self::assertTrue($context->isDeploy());
        $this->expectException(OffloadException::class);

        $context->isDryRun();
    }

    public function testIsDeployReadsServerArgvWhenNoneIsInjected(): void
    {
        $_SERVER['argv'] = ['staticforge', 'site:upload', '--dry-run'];
        $context = new InvocationContext();
        $context->attach(DeployApplication::create());

        self::assertTrue($context->isDeploy());
        self::assertTrue($context->isDryRun());
    }

    public function testResultsAreCachedAfterFirstUse(): void
    {
        $_SERVER['argv'] = ['staticforge', 'site:upload', '--test'];
        $context = new InvocationContext();
        $context->attach(DeployApplication::create());

        self::assertTrue($context->isDryRun());

        $_SERVER['argv'] = ['staticforge', 'list'];

        self::assertTrue($context->isDeploy());
        self::assertTrue($context->isDryRun());
    }

    public function testAttachingAnApplicationDiscardsTheCachedResult(): void
    {
        $context = new InvocationContext(['staticforge', 'site:upload']);
        $context->attach(new Application('empty'));

        self::assertFalse($context->isDeploy());

        $context->attach(DeployApplication::create());

        self::assertTrue($context->isDeploy());
    }
}
