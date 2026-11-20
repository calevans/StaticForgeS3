<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Storage;

use Calevans\StaticForgeS3\Exceptions\OffloadException;

/**
 * Remote object storage as the offloader and commands see it.
 *
 * Keys are complete bucket keys (prefix already applied by the caller). Every
 * method throws OffloadException on failure; none returns false. The one
 * exception to "throw on failure" is delete(), whose per-key failures are
 * returned so the caller knows exactly what is gone.
 */
interface ObjectStore
{
    /**
     * Upload a local file, streamed from disk. Large files use multipart. A
     * SHA-256 checksum is requested from the service when the store supports it.
     *
     * @param string|null $acl Canned ACL; null sends no ACL at all.
     * @throws OffloadException when the file is unreadable or the upload fails.
     */
    public function put(string $key, string $localFile, string $contentType, ?string $acl): void;

    /**
     * Size in bytes of the object, or null when it does not exist.
     *
     * @throws OffloadException on any failure other than "not found", including
     *                          access denied (which is not treated as absent).
     */
    public function headSize(string $key): ?int;

    /**
     * Stream the object to $destinationFile, replacing it. The parent directory
     * must exist. On failure no partial file is left at $destinationFile, and
     * a short or oversized download counts as failure.
     *
     * @throws OffloadException
     */
    public function download(string $key, string $destinationFile): void;

    /**
     * Every object whose key starts with $prefix, as key => size in bytes, in
     * bucket order. Paginated lazily; consume it once.
     *
     * @return iterable<string, int>
     * @throws OffloadException raised while iterating, when a page fails.
     */
    public function list(string $prefix): iterable;

    /**
     * Delete objects in batches. Deleting a key that does not exist succeeds.
     *
     * Returns the failures as key => reason; an empty array means every key
     * was deleted. A failed request fails its whole batch and every later
     * batch (reported with the reason "not attempted" for the later ones),
     * because continuing after, say, an authorization failure only repeats it.
     * Keys absent from the result were deleted. Does not throw for remote
     * failures.
     *
     * @param list<string> $keys
     * @return array<string, string>
     * @throws OffloadException when a key is empty (nothing is sent).
     */
    public function delete(array $keys): array;
}
