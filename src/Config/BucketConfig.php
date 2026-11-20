<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Config;

final readonly class BucketConfig
{
    public function __construct(
        public string $bucket,
        public string $region,
        public ?string $endpoint,
        #[\SensitiveParameter]
        public ?string $accessKey,
        #[\SensitiveParameter]
        public ?string $secretKey,
    ) {
    }

    public static function isValidName(string $bucket): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $bucket) === 1;
    }

    public static function isValidRegion(string $region): bool
    {
        return preg_match('/^[a-z0-9-]+$/D', $region) === 1;
    }

    /**
     * Credentials, query and fragment are refused, and so is plain http unless it stays on this machine.
     */
    public static function isValidEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if ($parts === false || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint) === 1) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        return $scheme === 'https' || ($scheme === 'http' && self::isLoopback($host));
    }

    private static function isLoopback(string $host): bool
    {
        return $host === 'localhost'
            || $host === '[::1]'
            || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.'));
    }

    public function url(): string
    {
        return $this->endpoint !== null
            ? $this->endpoint . '/' . $this->bucket
            : "https://{$this->bucket}.s3.{$this->region}.amazonaws.com";
    }

    /**
     * Whether url() is made of the same plain characters that a configured public_url may contain.
     */
    public function hasPlainUrl(): bool
    {
        return preg_match('#^https?://' . OffloadConfig::HOST_AND_PATH_PATTERN . '$#iD', $this->url()) === 1;
    }

    /**
     * Keeps credentials out of var_dump(), print_r() and error output.
     *
     * @return array<string, string|null>
     */
    public function __debugInfo(): array
    {
        return [
            'bucket' => $this->bucket,
            'region' => $this->region,
            'endpoint' => $this->endpoint,
            'accessKey' => $this->accessKey === null ? null : '***',
            'secretKey' => $this->secretKey === null ? null : '***',
        ];
    }
}
