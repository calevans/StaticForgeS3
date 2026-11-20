<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Manifest;

use Calevans\StaticForgeS3\Config\BucketConfig;
use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Tests\TestCase;

final class ManifestLocationTest extends TestCase
{
    public function testFromConfigTakesBucketEndpointAndPrefix(): void
    {
        $location = ManifestLocation::fromConfig(
            new BucketConfig('bkt', 'eu-west-1', 'https://s3.example.com', 'AK', 'SK'),
            new OffloadConfig(['mp3'], 'https://cdn.example.com', 'site', null)
        );

        self::assertSame('bkt', $location->bucket);
        self::assertSame('https://s3.example.com', $location->endpoint);
        self::assertSame('site', $location->prefix);
    }

    public function testEqualsIsTrueForIdenticalLocations(): void
    {
        self::assertTrue(
            (new ManifestLocation('b', null, 'p'))->equals(new ManifestLocation('b', null, 'p'))
        );
    }

    public function testEqualsIsFalseWhenAnyFieldDiffers(): void
    {
        $base = new ManifestLocation('b', 'https://e', 'p');

        self::assertFalse($base->equals(new ManifestLocation('other', 'https://e', 'p')));
        self::assertFalse($base->equals(new ManifestLocation('b', 'https://other', 'p')));
        self::assertFalse($base->equals(new ManifestLocation('b', null, 'p')));
        self::assertFalse($base->equals(new ManifestLocation('b', 'https://e', 'q')));
        self::assertFalse($base->equals(new ManifestLocation('b', 'https://e', '')));
    }

    public function testDescribeMentionsAllThreeFields(): void
    {
        $text = (new ManifestLocation('bkt', 'https://e', 'pre'))->describe();

        self::assertStringContainsString('bkt', $text);
        self::assertStringContainsString('https://e', $text);
        self::assertStringContainsString('pre', $text);
    }

    public function testDescribeHandlesNullEndpoint(): void
    {
        self::assertStringContainsString('bkt', (new ManifestLocation('bkt', null, ''))->describe());
    }
}
