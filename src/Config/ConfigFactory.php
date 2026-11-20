<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Config;

use Calevans\StaticForgeS3\Console\Text;
use Calevans\StaticForgeS3\Exceptions\OffloadException;

final class ConfigFactory
{
    private const DEFAULT_REGION = 'us-east-1';
    private const BLOCK_KEYS = ['extensions', 'public_url', 'prefix', 'acl'];
    private const EXTENSIONS_MESSAGE = 's3_offload.extensions must be a list of file extensions without a dot, '
        . 'e.g. [mp3, mp4]';

    /**
     * @param array<array-key, mixed> $siteConfig
     * @return array<array-key, mixed>|null null when there is no s3_offload block
     * @throws OffloadException when the block is not a mapping or carries credentials
     */
    public function block(array $siteConfig): ?array
    {
        $block = $siteConfig['s3_offload'] ?? null;
        if ($block === null) {
            return null;
        }

        if (!is_array($block)) {
            throw new OffloadException('s3_offload must be a mapping');
        }

        foreach (['key', 'secret'] as $forbidden) {
            if (array_key_exists($forbidden, $block)) {
                throw new OffloadException("s3_offload.{$forbidden} is not allowed: credentials belong in .env only");
            }
        }

        foreach (array_keys($block) as $key) {
            if (!in_array($key, self::BLOCK_KEYS, true)) {
                throw new OffloadException(sprintf(
                    's3_offload.%s is not a known setting; allowed: %s',
                    Text::plain((string) $key),
                    implode(', ', self::BLOCK_KEYS),
                ));
            }
        }

        return $block;
    }

    /**
     * @param array<array-key, mixed> $env
     * @throws OffloadException
     */
    public function bucket(array $env): BucketConfig
    {
        $bucket = $this->envString($env, 'S3_BUCKET')
            ?? throw new OffloadException('S3_BUCKET is required in .env');
        if (!BucketConfig::isValidName($bucket)) {
            throw new OffloadException(
                'S3_BUCKET must be 3-63 lowercase letters, digits, dots or hyphens, starting and ending with a '
                . 'letter or digit'
            );
        }

        $endpoint = $this->envString($env, 'S3_ENDPOINT');
        if ($endpoint !== null) {
            if (!BucketConfig::isValidEndpoint($endpoint)) {
                throw new OffloadException(
                    'S3_ENDPOINT must be an https URL without credentials, query or fragment '
                    . '(http is accepted only for localhost)'
                );
            }
            $endpoint = rtrim($endpoint, '/');
        }

        $accessKey = $this->envString($env, 'S3_ACCESS_KEY');
        $secretKey = $this->envString($env, 'S3_SECRET_KEY');
        if (($accessKey === null) !== ($secretKey === null)) {
            throw new OffloadException('S3_ACCESS_KEY and S3_SECRET_KEY must be set together');
        }

        $region = $this->envString($env, 'S3_REGION') ?? self::DEFAULT_REGION;
        if (!BucketConfig::isValidRegion($region)) {
            throw new OffloadException('S3_REGION must contain only lowercase letters, digits and hyphens');
        }

        return new BucketConfig(
            $bucket,
            $region,
            $endpoint,
            $accessKey,
            $secretKey,
        );
    }

    /**
     * @param array<array-key, mixed> $block as returned by block()
     * @throws OffloadException
     */
    public function offload(array $block, BucketConfig $bucket): OffloadConfig
    {
        $extensions = $this->extensions($block['extensions'] ?? null);

        $publicUrl = $block['public_url'] ?? null;
        if ($publicUrl !== null && (!is_string($publicUrl) || !OffloadConfig::isValidPublicUrl($publicUrl))) {
            throw new OffloadException(
                's3_offload.public_url must be an https URL of plain host and path characters, without '
                . 'credentials, query or fragment'
            );
        }

        $prefix = $block['prefix'] ?? '';
        if (!is_string($prefix) || !OffloadConfig::isValidPrefix($prefix)) {
            throw new OffloadException(
                's3_offload.prefix must be slash-separated segments with no leading or trailing slash, ".." '
                . 'or backslash'
            );
        }

        $acl = $block['acl'] ?? null;
        if ($acl !== null && (!is_string($acl) || preg_match('/^[a-z][a-z-]*$/', $acl) !== 1)) {
            throw new OffloadException('s3_offload.acl must be a canned ACL name such as public-read');
        }

        if ($publicUrl === null && !$bucket->hasPlainUrl()) {
            throw new OffloadException(
                'S3_ENDPOINT contains characters that cannot appear in a public URL: set s3_offload.public_url'
            );
        }

        return new OffloadConfig(
            $extensions,
            $publicUrl === null ? $bucket->url() : rtrim($publicUrl, '/'),
            $prefix,
            $acl,
        );
    }

    /**
     * @return list<string>
     */
    private function extensions(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new OffloadException(self::EXTENSIONS_MESSAGE);
        }

        $extensions = [];
        foreach ($value as $extension) {
            if (!is_string($extension) || preg_match('/^[A-Za-z0-9]+$/', $extension) !== 1) {
                throw new OffloadException(self::EXTENSIONS_MESSAGE);
            }
            $extensions[] = strtolower($extension);
        }

        return array_values(array_unique($extensions));
    }

    /**
     * @param array<array-key, mixed> $env
     */
    private function envString(array $env, string $name): ?string
    {
        $value = $env[$name] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
