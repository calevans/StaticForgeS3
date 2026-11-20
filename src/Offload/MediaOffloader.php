<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Offload;

use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Storage\ObjectStore;
use EICC\Utils\Log;

/**
 * Shared by the deploy hook and media:upload. The manifest is saved after every upload and
 * always before the local source is deleted, so a failure part-way leaves earlier files fully recorded.
 */
final class MediaOffloader
{
    public function __construct(
        private readonly ObjectStore $store,
        private readonly OffloadConfig $config,
        private readonly SourceTree $source,
        private readonly Log $log,
    ) {
    }

    /**
     * @param list<string> $paths offloadable build paths (SourceTree::offloadableIn()), in the order to process
     * @param array<string, int> $tagged path => media_length for files the podcast package tagged, whose output
     *                                   legitimately differs from the source but must be exactly that long
     * @param array<string, string> $durations captured itunes_duration per path
     * @throws OffloadException on any integrity, upload or verification failure
     */
    public function offload(
        string $buildRoot,
        array $paths,
        MediaManifest $manifest,
        array $tagged,
        array $durations,
        OffloadOptions $options,
    ): OffloadReport {
        $buildRoot = rtrim($buildRoot, '/');
        $replace = array_flip($options->replace);

        $uploaded = [];
        $unchanged = [];
        $deleted = [];
        $kept = [];

        foreach ($paths as $path) {
            $sourceFile = $this->source->pathFor($path);
            $snapshot = $this->stat($sourceFile);
            $sourceSha = $this->hash($sourceFile);
            // A file that moved under the hash read may have been hashed half-written: use it, never delete it.
            $stable = $this->stat($sourceFile) === $snapshot;
            $outputFile = $buildRoot . '/' . $path;
            $taggedLength = $tagged[$path] ?? null;
            $isTagged = $taggedLength !== null;

            $this->assertOutputMatches($path, $outputFile, $sourceFile, $sourceSha, $snapshot['size'], $taggedLength);

            // --replace wins over the hash check: it is how a vanished object or an evicted podcast episode that was
            // restored by media:download is uploaded again.
            $entry = $manifest->get($path);
            if ($entry === null || isset($replace[$path])) {
                $entry = $this->upload($path, $outputFile, $sourceSha, $isTagged, $durations);
                $manifest->put($path, $entry);
                $manifest->save();
                $uploaded[] = $path;
            } elseif ($this->isUnchanged($entry, $sourceSha)) {
                $unchanged[] = $path;
            } else {
                throw new OffloadException(
                    "{$path} differs from the copy in S3; run media:upload --replace {$path}"
                );
            }

            if ($options->keep) {
                $kept[$path] = 'kept by --keep';
                continue;
            }

            $reason = $stable
                ? $this->deleteSource($path, $sourceFile, $entry, $snapshot)
                : 'source changed while it was being hashed';
            if ($reason === null) {
                $deleted[] = $path;
            } else {
                $kept[$path] = $reason;
                $this->log->log('WARNING', "S3MediaOffload: kept {$path}: {$reason}");
            }
        }

        return new OffloadReport($uploaded, $unchanged, $deleted, $kept);
    }

    /**
     * The sha256 match covers a file restored by media:download, whose bytes are the uploaded (possibly tagged)
     * copy rather than the original source.
     */
    private function isUnchanged(ManifestEntry $entry, string $sourceSha): bool
    {
        return $sourceSha === $entry->sourceSha256 || $sourceSha === $entry->sha256;
    }

    /**
     * @param array<string, string> $durations
     */
    private function upload(
        string $path,
        string $outputFile,
        string $sourceSha,
        bool $isTagged,
        array $durations,
    ): ManifestEntry {
        $size = filesize($outputFile);
        if ($size === false) {
            throw new OffloadException("Cannot read the size of the build output for {$path}");
        }

        $type = ManifestEntry::servableType(mime_content_type($outputFile));

        $this->store->put($this->config->keyFor($path), $outputFile, $type, $this->config->acl);

        return new ManifestEntry(
            $size,
            $isTagged ? $this->hash($outputFile) : $sourceSha,
            $sourceSha,
            $type,
            $durations[$path] ?? null,
        );
    }

    /**
     * @param array{size: int, mtime: int, ctime: int, ino: int, dev: int} $snapshot
     * @return string|null why the file was kept, or null when it was deleted
     */
    private function deleteSource(string $path, string $sourceFile, ManifestEntry $entry, array $snapshot): ?string
    {
        // Any failure here, including a 403 for an absent key on a bucket without ListBucket, is fatal:
        // deleting the only local copy of something we cannot see in S3 is never acceptable.
        $remoteSize = $this->store->headSize($this->config->keyFor($path));
        if ($remoteSize !== $entry->size) {
            throw new OffloadException(sprintf(
                'S3 reports %s for %s but the manifest expects %d bytes; local copy kept',
                $remoteSize === null ? 'no object' : "{$remoteSize} bytes",
                $path,
                $entry->size,
            ));
        }

        if (!is_file($sourceFile) || is_link($sourceFile) || $this->stat($sourceFile) !== $snapshot) {
            return 'source changed during the run';
        }

        if (!$this->source->contains($sourceFile)) {
            return 'path resolves outside the source directory';
        }

        return @unlink($sourceFile) ? null : 'could not delete the local file';
    }

    private function assertOutputMatches(
        string $path,
        string $outputFile,
        string $sourceFile,
        string $sourceSha,
        int $sourceSize,
        ?int $taggedLength,
    ): void {
        clearstatcache(true, $outputFile);
        $outputSize = is_file($outputFile) ? filesize($outputFile) : false;

        if ($taggedLength !== null) {
            if ($outputSize === false || $outputSize === 0 || $outputSize !== $taggedLength) {
                throw new OffloadException("Build output for {$path} is not the {$taggedLength} bytes the podcast "
                    . 'package recorded; the build copy is partial or stale');
            }

            return;
        }

        if ($outputSize !== $sourceSize || $this->hash($outputFile) !== $sourceSha) {
            throw new OffloadException(
                "Build output for {$path} differs from {$sourceFile}; the build copy is partial or stale"
            );
        }
    }

    /**
     * @return array{size: int, mtime: int, ctime: int, ino: int, dev: int}
     */
    private function stat(string $file): array
    {
        clearstatcache(true, $file);
        $stat = stat($file);
        if ($stat === false) {
            throw new OffloadException("Cannot stat {$file}");
        }

        return [
            'size' => $stat['size'],
            'mtime' => $stat['mtime'],
            'ctime' => $stat['ctime'],
            'ino' => $stat['ino'],
            'dev' => $stat['dev'],
        ];
    }

    private function hash(string $file): string
    {
        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            throw new OffloadException("Cannot read {$file}");
        }

        return $hash;
    }
}
