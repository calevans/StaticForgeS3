<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Storage;

use Aws\CommandInterface;
use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\S3\ObjectUploader;
use Aws\S3\S3Client;
use Calevans\StaticForgeS3\Config\BucketConfig;
use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Exceptions\OffloadException;

final class S3ObjectStore implements ObjectStore
{
    private const DELETE_BATCH_SIZE = 1000;
    private const PART_SIZE = 16 * 1024 * 1024;
    private const CONNECT_TIMEOUT = 10;
    private const REQUEST_TIMEOUT = 3600;

    /**
     * @param bool $checksum Request SHA-256 checksums on upload. Turn off for
     *                       S3-compatible services that reject them.
     */
    public function __construct(
        private readonly S3Client $client,
        private readonly string $bucket,
        private readonly bool $checksum = true,
    ) {
    }

    public static function fromConfig(BucketConfig $config): self
    {
        return new self(new S3Client(self::clientArguments($config)), $config->bucket, $config->endpoint === null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function clientArguments(BucketConfig $config): array
    {
        $args = [
            'version' => 'latest',
            'region' => $config->region,
            'http' => [
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'timeout' => self::REQUEST_TIMEOUT,
            ],
        ];

        $custom = $config->endpoint !== null;
        if ($custom) {
            $args['endpoint'] = $config->endpoint;
            $args['use_path_style_endpoint'] = true;
            // The SDK's default adds CRC32 to every request, which many S3-compatible services reject.
            $args['request_checksum_calculation'] = 'when_required';
            $args['response_checksum_validation'] = 'when_required';
        }

        // An object, not a key/secret array: the SDK never has to guess the shape, and the secret stays out of
        // anything that dumps the arguments.
        if ($config->accessKey !== null && $config->secretKey !== null) {
            $args['credentials'] = new Credentials($config->accessKey, $config->secretKey);
        }

        return $args;
    }

    public function put(string $key, string $localFile, string $contentType, ?string $acl): void
    {
        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new OffloadException(sprintf('Cannot read "%s" for upload to "%s".', $localFile, $key));
        }

        $handle = fopen($localFile, 'rb');
        if ($handle === false) {
            throw new OffloadException(sprintf('Cannot open "%s" for upload to "%s".', $localFile, $key));
        }

        // ObjectUploader forwards 'params' to PutObject, CreateMultipartUpload and every UploadPart.
        $params = ['ContentType' => $contentType];
        if ($this->checksum) {
            $params['ChecksumAlgorithm'] = 'SHA256';
        }

        try {
            // ObjectUploader defaults the ACL to 'private' on both paths, so strip it unless one was asked for.
            $options = ['params' => $params, 'part_size' => self::PART_SIZE];
            if ($acl === null) {
                $dropAcl = static function (CommandInterface $command): void {
                    unset($command['ACL']);
                };
                $options['before_upload'] = $dropAcl;
                $options['before_initiate'] = $dropAcl;
            }

            $uploader = new ObjectUploader(
                $this->client,
                $this->bucket,
                $key,
                $handle,
                $acl ?? 'private',
                $options
            );
            $uploader->upload();
        } catch (\Throwable $e) {
            throw $this->wrap(sprintf('Upload of "%s" failed', $key), $e);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public function headSize(string $key): ?int
    {
        try {
            $result = $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
        } catch (AwsException $e) {
            if ($e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NotFound', 'NoSuchKey'], true)) {
                return null;
            }
            throw $this->wrap(sprintf('HEAD of "%s" failed', $key), $e);
        } catch (\Throwable $e) {
            throw $this->wrap(sprintf('HEAD of "%s" failed', $key), $e);
        }

        $length = $result['ContentLength'] ?? null;
        if (!is_int($length) && !(is_string($length) && ctype_digit($length))) {
            throw new OffloadException(sprintf('HEAD of "%s" returned no size.', $key));
        }

        return (int) $length;
    }

    public function download(string $key, string $destinationFile): void
    {
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key' => $key,
                'SaveAs' => $destinationFile,
            ]);

            $expected = $result['ContentLength'] ?? null;
            $actual = filesize($destinationFile);
            if ($actual === false) {
                throw new OffloadException(sprintf('Download of "%s" produced no file.', $key));
            }
            if ($expected !== null && (int) $expected !== $actual) {
                throw new OffloadException(sprintf(
                    'Download of "%s" is %d bytes, expected %d.',
                    $key,
                    $actual,
                    (int) $expected
                ));
            }
        } catch (\Throwable $e) {
            if (file_exists($destinationFile)) {
                @unlink($destinationFile);
            }
            throw $e instanceof OffloadException ? $e : $this->wrap(sprintf('Download of "%s" failed', $key), $e);
        }
    }

    public function list(string $prefix): iterable
    {
        try {
            $pages = $this->client->getPaginator('ListObjectsV2', [
                'Bucket' => $this->bucket,
                'Prefix' => $prefix,
            ]);

            foreach ($pages as $page) {
                foreach ($page['Contents'] ?? [] as $object) {
                    yield (string) $object['Key'] => (int) $object['Size'];
                }
            }
        } catch (\Throwable $e) {
            throw $this->wrap(sprintf('Listing "%s" failed', $prefix), $e);
        }
    }

    public function delete(array $keys): array
    {
        $keys = array_values(array_unique($keys));
        foreach ($keys as $key) {
            if ($key === '') {
                throw new OffloadException('Refusing to delete an empty key.');
            }
        }

        $failures = [];
        $batches = array_chunk($keys, self::DELETE_BATCH_SIZE);

        foreach ($batches as $index => $batch) {
            try {
                $result = $this->client->deleteObjects([
                    'Bucket' => $this->bucket,
                    'Delete' => [
                        'Objects' => array_map(static fn (string $key): array => ['Key' => $key], $batch),
                        'Quiet' => true,
                    ],
                ]);
            } catch (\Throwable $e) {
                $reason = $this->wrap('Delete request failed', $e)->getMessage();
                foreach ($batch as $key) {
                    $failures[$key] = $reason;
                }
                foreach (array_slice($batches, $index + 1) as $later) {
                    foreach ($later as $key) {
                        $failures[$key] = 'not attempted';
                    }
                }
                return $failures;
            }

            foreach ($result['Errors'] ?? [] as $error) {
                $failures[(string) $error['Key']] = Text::plain(trim(sprintf(
                    '%s %s',
                    (string) ($error['Code'] ?? ''),
                    (string) ($error['Message'] ?? '')
                )));
            }
        }

        return $failures;
    }

    /**
     * Built from the AWS error code and message rather than getMessage(), which
     * embeds the whole request description.
     */
    private function wrap(string $what, \Throwable $e): OffloadException
    {
        if ($e instanceof AwsException) {
            $detail = trim(sprintf('%s %s', (string) $e->getAwsErrorCode(), (string) $e->getAwsErrorMessage()));
            if ($detail === '') {
                $detail = 'request failed';
            }
        } elseif ($e->getPrevious() instanceof AwsException) {
            return $this->wrap($what, $e->getPrevious());
        } else {
            $detail = strtok($e->getMessage(), "\n") ?: $e::class;
        }

        return new OffloadException(sprintf('%s: %s', $what, Text::plain($detail)), 0, $e);
    }
}
