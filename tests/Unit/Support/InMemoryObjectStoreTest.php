<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Support;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Storage\ObjectStore;
use Calevans\StaticForgeS3\Tests\Support\InMemoryObjectStore;
use Calevans\StaticForgeS3\Tests\TestCase;

final class InMemoryObjectStoreTest extends TestCase
{
    private InMemoryObjectStore $fake;
    private ObjectStore $store;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->fake = new InMemoryObjectStore();
        $this->store = $this->fake;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function testPutHeadDownloadListDeleteRoundTrip(): void
    {
        $source = $this->tempFile('hello');
        $this->store->put('p/a.mp3', $source, 'audio/mpeg', 'public-read');
        $this->fake->seed('q/b.mp3', 'xy');

        self::assertSame(5, $this->store->headSize('p/a.mp3'));
        self::assertNull($this->store->headSize('missing'));
        self::assertSame('audio/mpeg', $this->fake->contentType('p/a.mp3'));
        self::assertSame('public-read', $this->fake->acl('p/a.mp3'));
        self::assertSame(['p/a.mp3' => 5], iterator_to_array($this->store->list('p/')));

        $destination = $this->tempFile('');
        $this->store->download('p/a.mp3', $destination);
        self::assertSame('hello', file_get_contents($destination));

        self::assertSame([], $this->store->delete(['p/a.mp3']));
        self::assertFalse($this->fake->has('p/a.mp3'));
        self::assertNull($this->fake->body('p/a.mp3'));
        self::assertSame(['q/b.mp3'], $this->fake->keys());
        self::assertContains('delete:p/a.mp3', $this->fake->calls());
    }

    public function testInjectedFailuresThrowOrAreReturned(): void
    {
        $this->fake->failOn('headSize', 'boom');
        try {
            $this->store->headSize('a');
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        $this->fake->seed('a', 'x');
        $this->fake->seed('b', 'x');
        $this->fake->failDeleteOf('b');
        self::assertSame(['b' => 'AccessDenied'], $this->store->delete(['a', 'b']));
        self::assertSame(['b'], $this->fake->keys());

        $this->fake->failOn('delete', 'down');
        self::assertSame(['b' => 'down'], $this->store->delete(['b']));
    }

    public function testDownloadOfMissingKeyThrows(): void
    {
        $this->expectException(OffloadException::class);
        $this->store->download('nope', $this->tempFile(''));
    }

    private function tempFile(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'sf-s3-');
        self::assertNotFalse($file);
        file_put_contents($file, $contents);
        $this->tempFiles[] = $file;

        return $file;
    }
}
