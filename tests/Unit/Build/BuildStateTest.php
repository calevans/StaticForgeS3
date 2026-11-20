<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Build;

use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Tests\TestCase;

final class BuildStateTest extends TestCase
{
    public function testFreshStateIsEmpty(): void
    {
        $state = new BuildState();

        self::assertSame([], $state->promised());
        self::assertSame([], $state->unresolved());
        self::assertSame([], $state->tagged());
        self::assertSame([], $state->durations());
    }

    public function testPromisedUnresolvedAndTaggedAreSortedDeduplicatedLists(): void
    {
        $state = new BuildState();
        foreach (['b.mp3', 'a.mp3', 'b.mp3'] as $path) {
            $state->markPromised($path);
            $state->markUnresolved($path);
        }

        self::assertSame(['a.mp3', 'b.mp3'], $state->promised());
        self::assertSame(['a.mp3', 'b.mp3'], $state->unresolved());
    }

    public function testTaggedKeepsTheRecordedMediaLengthPerPathSortedByPathAndLastWriteWins(): void
    {
        $state = new BuildState();
        $state->markTagged('b.mp3', 20);
        $state->markTagged('a.mp3', 10);
        $state->markTagged('b.mp3', 30);

        self::assertSame(['a.mp3' => 10, 'b.mp3' => 30], $state->tagged());
    }

    public function testFailuresAreRecordedInOrder(): void
    {
        $state = new BuildState();
        $state->recordFailure('first');
        $state->recordFailure('second');

        self::assertSame(['first', 'second'], $state->failures());
    }

    public function testNumericLookingPathsComeBackAsStrings(): void
    {
        $state = new BuildState();
        $state->markPromised('123');

        self::assertSame(['123'], $state->promised());
    }

    public function testSetsAreIndependent(): void
    {
        $state = new BuildState();
        $state->markPromised('a.mp3');

        self::assertSame([], $state->unresolved());
        self::assertSame([], $state->tagged());
    }

    public function testDurationsAreSortedByPathAndLastWriteWins(): void
    {
        $state = new BuildState();
        $state->recordDuration('b.mp3', '00:02:00');
        $state->recordDuration('a.mp3', '00:01:00');
        $state->recordDuration('b.mp3', '00:03:00');

        self::assertSame(['a.mp3' => '00:01:00', 'b.mp3' => '00:03:00'], $state->durations());
    }

    public function testResetClearsEverythingTheBuildObserved(): void
    {
        $state = new BuildState();
        $state->markPromised('a.mp3');
        $state->markUnresolved('b.mp3');
        $state->markTagged('c.mp3', 5);
        $state->recordDuration('c.mp3', '00:01:00');
        $state->recordFailure('boom');

        $state->reset();

        self::assertSame([], $state->promised());
        self::assertSame([], $state->unresolved());
        self::assertSame([], $state->tagged());
        self::assertSame([], $state->durations());
        self::assertSame([], $state->failures());
    }
}
