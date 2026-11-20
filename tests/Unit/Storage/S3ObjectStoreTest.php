<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Storage;

use Aws\CommandInterface;
use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Calevans\StaticForgeS3\Config\BucketConfig;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Storage\S3ObjectStore;
use Calevans\StaticForgeS3\Tests\TestCase;
use Psr\Http\Message\RequestInterface;

final class S3ObjectStoreTest extends TestCase
{
    private MockHandler $mock;
    private S3ObjectStore $store;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $this->store = new S3ObjectStore($this->client(), 'bucket');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function testPutSendsContentTypeChecksumAndNoAclWhenNullIsGiven(): void
    {
        $this->mock->append(new Result([]));

        $this->store->put('site/a.mp3', $this->tempFile('data'), 'audio/mpeg', null);

        $request = $this->mock->getLastRequest();
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertSame('PUT', $request->getMethod());
        self::assertStringContainsString('site/a.mp3', (string) $request->getUri());
        self::assertSame('audio/mpeg', $request->getHeaderLine('Content-Type'));
        self::assertSame('SHA256', $request->getHeaderLine('x-amz-sdk-checksum-algorithm'));
        self::assertTrue($request->hasHeader('x-amz-checksum-sha256'));
        self::assertFalse($request->hasHeader('x-amz-acl'));
    }

    public function testPutSendsConfiguredAcl(): void
    {
        $this->mock->append(new Result([]));

        $this->store->put('a.mp3', $this->tempFile('data'), 'audio/mpeg', 'public-read');

        self::assertSame('public-read', $this->mock->getLastRequest()?->getHeaderLine('x-amz-acl'));
    }

    public function testPutWithoutChecksumOmitsChecksumHeaders(): void
    {
        $store = new S3ObjectStore($this->client(), 'bucket', false);
        $this->mock->append(new Result([]));

        $store->put('a.mp3', $this->tempFile('data'), 'audio/mpeg', null);

        $request = $this->mock->getLastRequest();
        self::assertFalse($request?->hasHeader('x-amz-sdk-checksum-algorithm'));
    }

    public function testPutUsesMultipartForLargeFiles(): void
    {
        $file = $this->tempFile('');
        $handle = fopen($file, 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, 16 * 1024 * 1024 + 1);
        fclose($handle);

        $seen = [];
        $record = static function (Result $result) use (&$seen): callable {
            return static function (CommandInterface $command) use (&$seen, $result): Result {
                $seen[] = [$command->getName(), $command['ChecksumAlgorithm'] ?? null, $command['ACL'] ?? null];

                return $result;
            };
        };
        $this->mock->append($record(new Result(['UploadId' => 'u1'])));
        $this->mock->append($record(new Result(['ETag' => '"e1"', 'ChecksumSHA256' => 'c1'])));
        $this->mock->append($record(new Result(['ETag' => '"e2"', 'ChecksumSHA256' => 'c2'])));
        $this->mock->append($record(new Result([])));

        $this->store->put('big.mp4', $file, 'video/mp4', null);

        self::assertSame(
            ['CreateMultipartUpload', 'UploadPart', 'UploadPart', 'CompleteMultipartUpload'],
            array_column($seen, 0)
        );
        self::assertSame('SHA256', $seen[0][1]);
        self::assertSame('SHA256', $seen[1][1]);
        self::assertNull($seen[0][2]);
    }

    public function testPutThrowsOffloadExceptionOnServiceError(): void
    {
        $this->mock->append($this->s3Error('PutObject', 'AccessDenied', 'Access Denied', 403));

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('Upload of "a.mp3" failed: AccessDenied Access Denied');
        $this->store->put('a.mp3', $this->tempFile('data'), 'audio/mpeg', null);
    }

    public function testPutThrowsOffloadExceptionOnMultipartFailure(): void
    {
        $file = $this->tempFile('');
        $handle = fopen($file, 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, 16 * 1024 * 1024 + 1);
        fclose($handle);
        $this->mock->append($this->s3Error('CreateMultipartUpload', 'AccessDenied', 'Nope', 403));

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('AccessDenied Nope');
        $this->store->put('big.mp4', $file, 'video/mp4', null);
    }

    public function testPutThrowsWhenLocalFileIsMissing(): void
    {
        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('Cannot read');
        $this->store->put('a.mp3', sys_get_temp_dir() . '/sf-s3-does-not-exist', 'audio/mpeg', null);
    }

    public function testHeadSizeReturnsContentLength(): void
    {
        $this->mock->append(new Result(['ContentLength' => 1234]));

        self::assertSame(1234, $this->store->headSize('a.mp3'));
        self::assertSame('HEAD', $this->mock->getLastRequest()?->getMethod());
    }

    public function testHeadSizeReturnsNullWhenAbsent(): void
    {
        $this->mock->append($this->s3Error('HeadObject', 'NotFound', '', 404));

        self::assertNull($this->store->headSize('a.mp3'));
    }

    public function testHeadSizeThrowsOnAccessDenied(): void
    {
        $this->mock->append($this->s3Error('HeadObject', 'Forbidden', '', 403));

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('HEAD of "a.mp3" failed');
        $this->store->headSize('a.mp3');
    }

    public function testHeadSizeThrowsOnServerError(): void
    {
        $this->mock->append($this->s3Error('HeadObject', 'InternalError', 'Boom', 500));

        $this->expectException(OffloadException::class);
        $this->store->headSize('a.mp3');
    }

    public function testHeadSizeThrowsWhenSizeMissing(): void
    {
        $this->mock->append(new Result([]));

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('returned no size');
        $this->store->headSize('a.mp3');
    }

    public function testDownloadStreamsToDestination(): void
    {
        $destination = $this->tempFile('');
        $sink = null;
        $this->mock->append(static function (CommandInterface $command) use (&$sink): Result {
            $sink = $command['@http']['sink'] ?? null;
            file_put_contents((string) $sink, 'hello');

            return new Result(['ContentLength' => 5]);
        });

        $this->store->download('a.mp3', $destination);

        self::assertSame($destination, $sink);
        self::assertSame('hello', file_get_contents($destination));
    }

    public function testDownloadThrowsAndRemovesPartialFileOnError(): void
    {
        $destination = $this->tempFile('partial');
        $this->mock->append($this->s3Error('GetObject', 'NoSuchKey', 'Missing', 404));

        try {
            $this->store->download('a.mp3', $destination);
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('NoSuchKey Missing', $e->getMessage());
        }
        self::assertFileDoesNotExist($destination);
    }

    public function testDownloadThrowsOnSizeMismatch(): void
    {
        $destination = $this->tempFile('');
        $this->mock->append(static function (CommandInterface $command): Result {
            file_put_contents((string) $command['@http']['sink'], 'abc');

            return new Result(['ContentLength' => 10]);
        });

        try {
            $this->store->download('a.mp3', $destination);
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('is 3 bytes, expected 10', $e->getMessage());
        }
        self::assertFileDoesNotExist($destination);
    }

    public function testListPaginatesAndReturnsKeySizeMap(): void
    {
        $this->mock->append(new Result([
            'Contents' => [['Key' => 'p/a.mp3', 'Size' => 1], ['Key' => 'p/b.mp3', 'Size' => 2]],
            'IsTruncated' => true,
            'NextContinuationToken' => 'tok',
        ]));
        $this->mock->append(function (CommandInterface $command): Result {
            self::assertSame('tok', $command['ContinuationToken']);
            self::assertSame('p/', $command['Prefix']);

            return new Result(['Contents' => [['Key' => 'p/c.mp4', 'Size' => 3]], 'IsTruncated' => false]);
        });

        self::assertSame(
            ['p/a.mp3' => 1, 'p/b.mp3' => 2, 'p/c.mp4' => 3],
            iterator_to_array($this->store->list('p/'))
        );
    }

    public function testListOfEmptyPrefixYieldsNothing(): void
    {
        $this->mock->append(new Result(['KeyCount' => 0]));

        self::assertSame([], iterator_to_array($this->store->list('p/')));
    }

    public function testListThrowsOffloadExceptionWhenAPageFails(): void
    {
        $this->mock->append(new Result([
            'Contents' => [['Key' => 'p/a.mp3', 'Size' => 1]],
            'NextContinuationToken' => 'tok',
        ]));
        $this->mock->append($this->s3Error('ListObjectsV2', 'AccessDenied', 'Nope', 403));

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('Listing "p/" failed: AccessDenied Nope');
        iterator_to_array($this->store->list('p/'));
    }

    public function testDeleteSendsOneQuietBatchAndReturnsNoFailures(): void
    {
        $this->mock->append(function (CommandInterface $command): Result {
            self::assertSame('DeleteObjects', $command->getName());
            self::assertSame([['Key' => 'a'], ['Key' => 'b']], $command['Delete']['Objects']);
            self::assertTrue($command['Delete']['Quiet']);

            return new Result([]);
        });

        self::assertSame([], $this->store->delete(['a', 'b', 'a']));
    }

    public function testDeleteWithNoKeysMakesNoRequest(): void
    {
        self::assertSame([], $this->store->delete([]));
        self::assertCount(0, $this->mock);
    }

    public function testDeleteSplitsIntoBatchesOfAThousand(): void
    {
        $sizes = [];
        $record = static function (CommandInterface $command) use (&$sizes): Result {
            $sizes[] = count($command['Delete']['Objects']);

            return new Result([]);
        };
        $this->mock->append($record, $record);

        $keys = array_map(static fn (int $i): string => 'k' . $i, range(1, 1001));

        self::assertSame([], $this->store->delete($keys));
        self::assertSame([1000, 1], $sizes);
    }

    public function testDeleteReturnsPerKeyErrors(): void
    {
        $this->mock->append(new Result([
            'Errors' => [['Key' => 'b', 'Code' => 'AccessDenied', 'Message' => 'Denied']],
        ]));

        self::assertSame(['b' => 'AccessDenied Denied'], $this->store->delete(['a', 'b']));
    }

    public function testDeleteFailedRequestFailsBatchAndLaterBatches(): void
    {
        $this->mock->append($this->s3Error('DeleteObjects', 'AccessDenied', 'Nope', 403));
        $keys = array_map(static fn (int $i): string => 'k' . $i, range(1, 1001));

        $failures = $this->store->delete($keys);

        self::assertCount(1001, $failures);
        self::assertSame('Delete request failed: AccessDenied Nope', $failures['k1']);
        self::assertSame('not attempted', $failures['k1001']);
    }

    public function testDeleteRejectsEmptyKeyBeforeSendingAnything(): void
    {
        $this->expectException(OffloadException::class);
        try {
            $this->store->delete(['a', '']);
        } finally {
            self::assertCount(0, $this->mock);
        }
    }

    public function testFromConfigBuildsStoreWithoutNetworkAccess(): void
    {
        $store = S3ObjectStore::fromConfig(
            new BucketConfig('b', 'us-east-1', 'https://minio.test:9000', 'k', 's3cr3t')
        );
        $default = S3ObjectStore::fromConfig(new BucketConfig('b', 'eu-west-1', null, null, null));

        self::assertInstanceOf(S3ObjectStore::class, $store);
        self::assertInstanceOf(S3ObjectStore::class, $default);
    }

    public function testClientArgumentsPassCredentialsAsACredentialsObject(): void
    {
        $args = S3ObjectStore::clientArguments(new BucketConfig('bkt', 'us-east-1', null, 'AKIA-X', 'SECRET-X'));

        self::assertInstanceOf(Credentials::class, $args['credentials']);
        self::assertSame('AKIA-X', $args['credentials']->getAccessKeyId());
        self::assertSame('SECRET-X', $args['credentials']->getSecretKey());
    }

    public function testClientArgumentsLeaveCredentialsToTheSdkChainWhenNoneAreConfigured(): void
    {
        $args = S3ObjectStore::clientArguments(new BucketConfig('bkt', 'eu-west-1', null, null, null));

        self::assertArrayNotHasKey('credentials', $args);
        self::assertArrayNotHasKey('endpoint', $args);
        self::assertSame('eu-west-1', $args['region']);
    }

    public function testClientArgumentsForACustomEndpointUsePathStyleAndRequiredOnlyChecksums(): void
    {
        $args = S3ObjectStore::clientArguments(
            new BucketConfig('bkt', 'us-east-1', 'https://s3.example.com', 'k', 's')
        );

        self::assertSame('https://s3.example.com', $args['endpoint']);
        self::assertTrue($args['use_path_style_endpoint']);
        self::assertSame('when_required', $args['request_checksum_calculation']);
    }

    public function testControlCharactersInAwsErrorMessagesAreStripped(): void
    {
        $this->mock->append($this->s3Error('PutObject', 'AccessDenied', "Denied\e[2J\r\nfake: ok\u{9b}\u{202E}", 403));

        try {
            $this->store->put('a.mp3', $this->tempFile('data'), 'audio/mpeg', null);
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertSame('Upload of "a.mp3" failed: AccessDenied Denied?[2J??fake: ok??', $e->getMessage());
        }
    }

    public function testControlCharactersInPerKeyDeleteErrorsAreStripped(): void
    {
        $this->mock->append(new Result([
            'Errors' => [['Key' => 'b', 'Code' => 'AccessDenied', 'Message' => "Denied\e[2Jx"]],
        ]));

        self::assertSame(['b' => 'AccessDenied Denied?[2Jx'], $this->store->delete(['b']));
    }

    public function testErrorMessagesNeverContainCredentials(): void
    {
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLEKEY', 'secret' => 's3cr3t-value'],
            'handler' => $this->mock,
        ]);
        $this->mock->append($this->s3Error('HeadObject', 'InternalError', 'Boom', 500));

        try {
            (new S3ObjectStore($client, 'bucket'))->headSize('a.mp3');
            self::fail('Expected OffloadException');
        } catch (OffloadException $e) {
            self::assertStringNotContainsString('s3cr3t-value', $e->getMessage());
            self::assertStringNotContainsString('AKIAEXAMPLEKEY', $e->getMessage());
        }
    }

    private function client(): S3Client
    {
        return new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $this->mock,
        ]);
    }

    private function s3Error(string $operation, string $code, string $message, int $status): S3Exception
    {
        $command = $this->client()->getCommand($operation, ['Bucket' => 'bucket', 'Key' => 'k']);

        return new S3Exception(
            sprintf('Error executing "%s"', $operation),
            $command,
            [
                'code' => $code,
                'message' => $message,
                'response' => new \GuzzleHttp\Psr7\Response($status),
            ]
        );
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
