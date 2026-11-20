<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Offload;

use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Tests\Support\SiteFixture;
use Calevans\StaticForgeS3\Tests\TestCase;

final class SiteSetupTest extends TestCase
{
    private SiteFixture $site;

    protected function tearDown(): void
    {
        $this->site->cleanup();
    }

    public function testResolveIsNullForAnUnconfiguredSite(): void
    {
        $this->site = new SiteFixture(null);

        self::assertNull($this->site->setup->resolve());
    }

    public function testRequireThrowsForAnUnconfiguredSite(): void
    {
        $this->site = new SiteFixture(null);

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('not configured');

        $this->site->setup->require();
    }

    public function testResolveCarriesTheSourceTreeBuiltOnce(): void
    {
        $this->site = new SiteFixture();

        $ready = $this->site->setup->resolve();

        self::assertNotNull($ready);
        self::assertSame($this->site->source, $ready->source->root());
        self::assertSame('test-bucket', $ready->bucket->bucket);
    }

    public function testManifestWithoutAnOffloadBlockThrows(): void
    {
        $this->site = new SiteFixture(null);
        $this->site->manifest([]);

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('siteconfig has no s3_offload block');

        $this->site->setup->resolve();
    }

    public function testManifestForAnotherBucketThrows(): void
    {
        $this->site = new SiteFixture();
        $this->site->manifest([], [], 'other-bucket');

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('other-bucket');

        $this->site->setup->resolve();
    }

    public function testInvalidConfigurationThrows(): void
    {
        $this->site = new SiteFixture(['extensions' => 'mp3']);

        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('s3_offload.extensions');

        $this->site->setup->resolve();
    }
}
