<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Config;

use Calevans\StaticForgeS3\Config\BucketConfig;
use Calevans\StaticForgeS3\Tests\TestCase;

final class BucketConfigTest extends TestCase
{
    private const ACCESS = 'AKIAEXAMPLEACCESS123';
    private const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

    private function config(): BucketConfig
    {
        return new BucketConfig('bkt', 'eu-west-1', 'https://s3.example.com', self::ACCESS, self::SECRET);
    }

    public function testUrlDefaultsToTheVirtualHostedAwsBucketUrl(): void
    {
        self::assertSame(
            'https://bkt.s3.eu-west-1.amazonaws.com',
            (new BucketConfig('bkt', 'eu-west-1', null, null, null))->url(),
        );
    }

    public function testUrlForACustomEndpointIsEndpointSlashBucket(): void
    {
        self::assertSame('https://s3.example.com/bkt', $this->config()->url());
    }

    public function testVarDumpDoesNotLeakCredentials(): void
    {
        ob_start();
        var_dump($this->config());
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString(self::ACCESS, $output);
        self::assertStringNotContainsString(self::SECRET, $output);
        self::assertStringContainsString('bkt', $output);
    }

    public function testPrintRDoesNotLeakCredentials(): void
    {
        $output = print_r($this->config(), true);

        self::assertStringNotContainsString(self::ACCESS, $output);
        self::assertStringNotContainsString(self::SECRET, $output);
        self::assertStringContainsString('eu-west-1', $output);
    }

    public function testDebugInfoMasksPresentCredentials(): void
    {
        $info = $this->config()->__debugInfo();

        self::assertSame('***', $info['accessKey']);
        self::assertSame('***', $info['secretKey']);
        self::assertSame('bkt', $info['bucket']);
        self::assertSame('https://s3.example.com', $info['endpoint']);
    }

    public function testDebugInfoKeepsAbsentCredentialsNull(): void
    {
        $info = (new BucketConfig('bkt', 'us-east-1', null, null, null))->__debugInfo();

        self::assertNull($info['accessKey']);
        self::assertNull($info['secretKey']);
        self::assertNull($info['endpoint']);
    }

    public function testCredentialsRemainReadableForTheClientBuilder(): void
    {
        $config = $this->config();

        self::assertSame(self::ACCESS, $config->accessKey);
        self::assertSame(self::SECRET, $config->secretKey);
    }

    public function testHasPlainUrlRejectsCharactersOutsideThePublicUrlAllowlist(): void
    {
        self::assertTrue($this->config()->hasPlainUrl());
        self::assertTrue((new BucketConfig('bkt', 'eu-west-1', null, null, null))->hasPlainUrl());
        self::assertFalse((new BucketConfig('bkt', 'r', 'https://s3.example.com/a<b', null, null))->hasPlainUrl());
        self::assertFalse((new BucketConfig('bkt', 'r', 'https://[::1]:9000', null, null))->hasPlainUrl());
    }
}
