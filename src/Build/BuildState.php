<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Build;

/**
 * What the current build observed. One instance is shared by Feature and the commands and cleared at PRE_LOOP.
 */
final class BuildState
{
    /** @var array<string, true> */
    private array $promised = [];

    /** @var array<string, true> */
    private array $unresolved = [];

    /** @var array<string, int> path => media_length the podcast package recorded */
    private array $tagged = [];

    /** @var array<string, string> */
    private array $durations = [];

    /** @var list<string> */
    private array $failures = [];

    public function reset(): void
    {
        $this->promised = [];
        $this->unresolved = [];
        $this->tagged = [];
        $this->durations = [];
        $this->failures = [];
    }

    public function markPromised(string $path): void
    {
        $this->promised[$path] = true;
    }

    public function markUnresolved(string $path): void
    {
        $this->unresolved[$path] = true;
    }

    public function markTagged(string $path, int $length): void
    {
        $this->tagged[$path] = $length;
    }

    public function recordFailure(string $message): void
    {
        $this->failures[] = $message;
    }

    public function recordDuration(string $path, string $duration): void
    {
        $this->durations[$path] = $duration;
    }

    /**
     * @return list<string>
     */
    public function promised(): array
    {
        return self::keys($this->promised);
    }

    /**
     * @return list<string>
     */
    public function unresolved(): array
    {
        return self::keys($this->unresolved);
    }

    /**
     * @return array<string, int> path => the size the podcast package says the build output has
     */
    public function tagged(): array
    {
        $tagged = $this->tagged;
        ksort($tagged, SORT_STRING);

        return $tagged;
    }

    /**
     * Rewrite-listener failures during a deploy build, which must stop the deploy rather than be logged away.
     *
     * @return list<string>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * @return array<string, string>
     */
    public function durations(): array
    {
        $durations = $this->durations;
        ksort($durations, SORT_STRING);

        return $durations;
    }

    /**
     * @param array<string, true> $set
     * @return list<string>
     */
    private static function keys(array $set): array
    {
        $keys = array_map(strval(...), array_keys($set));
        sort($keys, SORT_STRING);

        return $keys;
    }
}
