<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Offload;

use Calevans\StaticForgeS3\Offload\OffloadOptions;
use Calevans\StaticForgeS3\Offload\OffloadReport;
use Calevans\StaticForgeS3\Tests\TestCase;

final class OffloadValueObjectsTest extends TestCase
{
    public function testOptionsDefaultToDeletingSourcesAndReplacingNothing(): void
    {
        $options = new OffloadOptions();

        self::assertFalse($options->keep);
        self::assertSame([], $options->replace);
    }

    public function testOptionsCarryKeepAndReplace(): void
    {
        $options = new OffloadOptions(keep: true, replace: ['assets/a.mp3']);

        self::assertTrue($options->keep);
        self::assertSame(['assets/a.mp3'], $options->replace);
    }

    public function testReportCarriesEveryList(): void
    {
        $report = new OffloadReport(['u'], ['n'], ['d'], ['k' => 'why']);

        self::assertSame(['u'], $report->uploaded);
        self::assertSame(['n'], $report->unchanged);
        self::assertSame(['d'], $report->deleted);
        self::assertSame(['k' => 'why'], $report->kept);
    }
}
