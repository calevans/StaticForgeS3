<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Config;

use Calevans\StaticForgeS3\Config\ConfigFactory;
use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Exceptions\OffloadException;
use Calevans\StaticForgeS3\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConfigFactoryTest extends TestCase
{
    private ConfigFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new ConfigFactory();
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, mixed> $env
     */
    private function create(array $block, array $env = ['S3_BUCKET' => 'bkt']): OffloadConfig
    {
        $block = $this->factory->block(['s3_offload' => $block]);
        self::assertNotNull($block);

        return $this->factory->offload($block, $this->factory->bucket($env));
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, mixed> $env
     */
    private function assertInvalidNaming(string $key, array $block, array $env = ['S3_BUCKET' => 'bkt']): void
    {
        try {
            $this->create($block, $env);
        } catch (OffloadException $e) {
            self::assertStringContainsString($key, $e->getMessage());

            return;
        }

        self::fail('expected an OffloadException for ' . json_encode($block));
    }

    public function testBlockIsNullWhenNoBlockPresent(): void
    {
        self::assertNull($this->factory->block([]));
        self::assertNull($this->factory->block(['other' => 1]));
        self::assertNull($this->factory->block(['s3_offload' => null]));
    }

    public function testBlockThrowsWhenItIsNotAMapping(): void
    {
        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('s3_offload must be a mapping');

        $this->factory->block(['s3_offload' => 'mp3']);
    }

    public function testValidMinimalConfig(): void
    {
        $offload = $this->create(['extensions' => ['mp3']]);
        $bucket = $this->factory->bucket(['S3_BUCKET' => 'bkt']);

        self::assertSame(['mp3'], $offload->extensions);
        self::assertSame('', $offload->prefix);
        self::assertNull($offload->acl);
        self::assertSame('bkt', $bucket->bucket);
        self::assertSame('us-east-1', $bucket->region);
        self::assertNull($bucket->endpoint);
        self::assertNull($bucket->accessKey);
        self::assertNull($bucket->secretKey);
    }

    public function testValidFullConfig(): void
    {
        $env = [
            'S3_BUCKET' => 'bkt',
            'S3_REGION' => 'eu-west-1',
            'S3_ENDPOINT' => 'https://s3.example.com/',
            'S3_ACCESS_KEY' => 'AK',
            'S3_SECRET_KEY' => 'SK',
        ];
        $offload = $this->create(
            [
                'extensions' => ['mp3', 'mp4'],
                'public_url' => 'https://media.example.com/',
                'prefix' => 'my-site/media',
                'acl' => 'public-read',
            ],
            $env
        );
        $bucket = $this->factory->bucket($env);

        self::assertSame('https://media.example.com', $offload->publicUrl);
        self::assertSame('my-site/media', $offload->prefix);
        self::assertSame('public-read', $offload->acl);
        self::assertSame('eu-west-1', $bucket->region);
        self::assertSame('https://s3.example.com', $bucket->endpoint);
        self::assertSame('AK', $bucket->accessKey);
        self::assertSame('SK', $bucket->secretKey);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidExtensionsProvider(): array
    {
        return [
            'missing' => [null],
            'string' => ['mp3'],
            'mapping' => [['a' => 'mp3']],
            'int member' => [[3]],
            'nested array member' => [[['mp3']]],
            'leading dot' => [['.mp3']],
            'empty string member' => [['']],
            'slash in member' => [['mp3/x']],
            'space in member' => [['m p3']],
        ];
    }

    #[DataProvider('invalidExtensionsProvider')]
    public function testInvalidExtensionsNameTheKey(mixed $extensions): void
    {
        $block = $extensions === null ? [] : ['extensions' => $extensions];

        $this->assertInvalidNaming('s3_offload.extensions', $block);
    }

    public function testExtensionsAreLowercasedAndDeduplicated(): void
    {
        $result = $this->create(['extensions' => ['MP3', 'Mp4', 'mp3', 'mp4']]);

        self::assertSame(['mp3', 'mp4'], $result->extensions);
    }

    public function testEmptyExtensionsListIsValid(): void
    {
        $result = $this->create(['extensions' => []]);

        self::assertSame([], $result->extensions);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidPublicUrlProvider(): array
    {
        return [
            'http' => ['http://media.example.com'],
            'ftp' => ['ftp://media.example.com'],
            'no scheme' => ['media.example.com'],
            'scheme-relative' => ['//media.example.com'],
            'no host' => ['https://'],
            'credentials' => ['https://user:pw@media.example.com'],
            'user only' => ['https://user@media.example.com'],
            'query' => ['https://media.example.com?x=1'],
            'fragment' => ['https://media.example.com#x'],
            'whitespace' => ['https://media.example.com/a b'],
            'backslash' => ['https://media.example.com\\x'],
            'not a string' => [42],
            'empty string' => [''],
            'double quote' => ['https://media.example.com/a"onload="x'],
            'single quote' => ["https://media.example.com/a'b"],
            'angle brackets' => ['https://media.example.com/<script>'],
            'backtick' => ['https://media.example.com/a`b'],
            'tab' => ["https://media.example.com/a\tb"],
            'trailing newline' => ["https://media.example.com\n"],
            'underscore host' => ['https://media_x.example.com'],
            'ipv6 host' => ['https://[::1]/x'],
        ];
    }

    #[DataProvider('invalidPublicUrlProvider')]
    public function testInvalidPublicUrlNamesTheKey(mixed $url): void
    {
        $this->assertInvalidNaming('s3_offload.public_url', ['extensions' => ['mp3'], 'public_url' => $url]);
    }

    public function testHttpsPublicUrlIsAcceptedCaseInsensitivelyAndTrailingSlashesTrimmed(): void
    {
        $result = $this->create(['extensions' => ['mp3'], 'public_url' => 'HTTPS://Media.example.com/base//']);

        self::assertSame('HTTPS://Media.example.com/base', $result->publicUrl);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidPrefixProvider(): array
    {
        return [
            'leading slash' => ['/site'],
            'trailing slash' => ['site/'],
            'empty segment' => ['a//b'],
            'dot dot' => ['a/../b'],
            'only dot dot' => ['..'],
            'dot segment' => ['a/./b'],
            'backslash' => ['a\\b'],
            'control character' => ["a\x01b"],
            'newline' => ["a\nb"],
            'not a string' => [['a']],
        ];
    }

    #[DataProvider('invalidPrefixProvider')]
    public function testInvalidPrefixNamesTheKey(mixed $prefix): void
    {
        $this->assertInvalidNaming('s3_offload.prefix', ['extensions' => ['mp3'], 'prefix' => $prefix]);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function emptyPrefixProvider(): array
    {
        return [
            'absent' => [null],
            'empty string' => [''],
        ];
    }

    #[DataProvider('emptyPrefixProvider')]
    public function testAbsentOrEmptyPrefixMeansNoPrefix(mixed $prefix): void
    {
        $result = $this->create(['extensions' => ['mp3'], 'prefix' => $prefix]);

        self::assertSame('', $result->prefix);
    }

    public function testNestedPrefixIsAccepted(): void
    {
        $result = $this->create(['extensions' => ['mp3'], 'prefix' => 'a/b.c/d_e']);

        self::assertSame('a/b.c/d_e', $result->prefix);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function credentialKeyProvider(): array
    {
        return ['key' => ['key'], 'secret' => ['secret']];
    }

    #[DataProvider('credentialKeyProvider')]
    public function testCredentialsInYamlAreRejectedNamingTheKey(string $name): void
    {
        $this->assertInvalidNaming("s3_offload.{$name}", ['extensions' => ['mp3'], $name => 'x']);
    }

    public function testCredentialsInYamlAreRejectedEvenWhenNull(): void
    {
        $this->assertInvalidNaming('s3_offload.key', ['extensions' => ['mp3'], 'key' => null]);
    }

    public function testCredentialErrorDoesNotEchoTheSecretValue(): void
    {
        try {
            $this->create(['extensions' => ['mp3'], 'secret' => 'hunter2-supersecret']);
            self::fail('expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringNotContainsString('hunter2-supersecret', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidAclProvider(): array
    {
        return [
            'uppercase' => ['Public-Read'],
            'space' => ['public read'],
            'digit start' => ['1public'],
            'not a string' => [true],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidAclProvider')]
    public function testInvalidAclNamesTheKey(mixed $acl): void
    {
        $this->assertInvalidNaming('s3_offload.acl', ['extensions' => ['mp3'], 'acl' => $acl]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function missingBucketProvider(): array
    {
        return [
            'absent' => [[]],
            'empty' => [['S3_BUCKET' => '']],
            'whitespace' => [['S3_BUCKET' => '   ']],
            'not a string' => [['S3_BUCKET' => false]],
        ];
    }

    /**
     * @param array<string, mixed> $env
     */
    #[DataProvider('missingBucketProvider')]
    public function testMissingBucketIsInvalidAndNamesTheVariable(array $env): void
    {
        $this->assertInvalidNaming('S3_BUCKET', ['extensions' => ['mp3']], $env);
    }

    public function testBucketAndRegionAreTrimmed(): void
    {
        $result = $this->factory->bucket(['S3_BUCKET' => ' bkt ', 'S3_REGION' => ' ap-south-1 ']);

        self::assertSame('bkt', $result->bucket);
        self::assertSame('ap-south-1', $result->region);
    }

    public function testEmptyRegionFallsBackToDefault(): void
    {
        $result = $this->factory->bucket(['S3_BUCKET' => 'bkt', 'S3_REGION' => '']);

        self::assertSame('us-east-1', $result->region);
    }

    public function testDefaultPublicUrlForAwsUsesBucketAndRegion(): void
    {
        $result = $this->create(['extensions' => ['mp3']], ['S3_BUCKET' => 'bkt', 'S3_REGION' => 'eu-west-1']);

        self::assertSame('https://bkt.s3.eu-west-1.amazonaws.com', $result->publicUrl);
    }

    public function testDefaultPublicUrlForAwsUsesDefaultRegion(): void
    {
        $result = $this->create(['extensions' => ['mp3']]);

        self::assertSame('https://bkt.s3.us-east-1.amazonaws.com', $result->publicUrl);
    }

    public function testDefaultPublicUrlForCustomEndpointIsEndpointSlashBucket(): void
    {
        $result = $this->create(
            ['extensions' => ['mp3']],
            ['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => 'https://nyc3.example.com/']
        );

        self::assertSame('https://nyc3.example.com/bkt', $result->publicUrl);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function implausibleEndpointProvider(): array
    {
        return [
            'angle bracket in path' => ['https://s3.example.com/a<b'],
            'quote in path' => ['https://s3.example.com/a"b'],
            'pipe in path' => ['https://s3.example.com/a|b'],
            'non-ascii host' => ['https://s3.ex' . "\u{e4}" . 'mple.com'],
            'bidi override in path' => ['https://s3.example.com/' . "\u{202E}" . 'x'],
        ];
    }

    #[DataProvider('implausibleEndpointProvider')]
    public function testDefaultPublicUrlFromAnEndpointWithUnusualCharactersIsRefused(string $endpoint): void
    {
        $this->assertInvalidNaming('s3_offload.public_url', ['extensions' => ['mp3']], [
            'S3_BUCKET' => 'bkt',
            'S3_ENDPOINT' => $endpoint,
        ]);
    }

    public function testAnExplicitPublicUrlSkipsTheEndpointCharacterCheck(): void
    {
        $result = $this->create(
            ['extensions' => ['mp3'], 'public_url' => 'https://cdn.example.com'],
            ['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => 'https://s3.example.com/a<b']
        );

        self::assertSame('https://cdn.example.com', $result->publicUrl);
    }

    public function testDefaultPublicUrlAcceptsAPathEndpointAndLoopbackHttp(): void
    {
        $path = $this->create(['extensions' => ['mp3']], ['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => 'https://h.io/s3']);
        $local = $this->create(
            ['extensions' => ['mp3']],
            ['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => 'http://localhost:9000']
        );

        self::assertSame('https://h.io/s3/bkt', $path->publicUrl);
        self::assertSame('http://localhost:9000/bkt', $local->publicUrl);
    }

    public function testExplicitPublicUrlOverridesEndpointDefault(): void
    {
        $result = $this->create(
            ['extensions' => ['mp3'], 'public_url' => 'https://cdn.example.com'],
            ['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => 'https://nyc3.example.com']
        );

        self::assertSame('https://cdn.example.com', $result->publicUrl);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEndpointProvider(): array
    {
        return [
            'no scheme' => ['s3.example.com'],
            'ftp' => ['ftp://s3.example.com'],
            'credentials' => ['https://u:p@s3.example.com'],
            'query' => ['https://s3.example.com?x=1'],
            'fragment' => ['https://s3.example.com#x'],
        ];
    }

    #[DataProvider('invalidEndpointProvider')]
    public function testInvalidEndpointNamesTheVariable(string $endpoint): void
    {
        $this->assertInvalidNaming(
            'S3_ENDPOINT',
            ['extensions' => ['mp3']],
            ['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => $endpoint]
        );
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function halfCredentialsProvider(): array
    {
        return [
            'only access' => [['S3_BUCKET' => 'bkt', 'S3_ACCESS_KEY' => 'AK']],
            'only secret' => [['S3_BUCKET' => 'bkt', 'S3_SECRET_KEY' => 'SK']],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('halfCredentialsProvider')]
    public function testHalfSpecifiedCredentialsAreInvalid(array $env): void
    {
        $this->expectException(OffloadException::class);
        $this->expectExceptionMessage('S3_ACCESS_KEY and S3_SECRET_KEY must be set together');

        $this->factory->bucket($env);
    }

    public function testPublicUrlAcceptsPortAndPathPunctuation(): void
    {
        $result = $this->create(['extensions' => ['mp3'], 'public_url' => 'https://cdn.example.com:8443/a_b~c/d%20e']);

        self::assertSame('https://cdn.example.com:8443/a_b~c/d%20e', $result->publicUrl);
    }

    public function testUnknownBlockKeysAreRejectedNamingTheKey(): void
    {
        $this->assertInvalidNaming('s3_offload.bucket', ['extensions' => ['mp3'], 'bucket' => 'other']);
        $this->assertInvalidNaming('s3_offload.pubic_url', ['extensions' => ['mp3'], 'pubic_url' => 'https://x.com']);
    }

    public function testUnknownKeyNameIsCleanedBeforeItIsEchoed(): void
    {
        try {
            $this->factory->block(['s3_offload' => ["ev\x1bil" => 1]]);
            self::fail('expected an OffloadException');
        } catch (OffloadException $e) {
            self::assertStringContainsString('s3_offload.ev?il', $e->getMessage());
        }
    }

    public function testKnownBlockKeysAreAllAccepted(): void
    {
        $block = ['extensions' => ['mp3'], 'public_url' => 'https://x.example.com', 'prefix' => 'p', 'acl' => null];

        self::assertSame($block, $this->factory->block(['s3_offload' => $block]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBucketProvider(): array
    {
        return [
            'too short' => ['ab'],
            'too long' => [str_repeat('a', 64)],
            'uppercase' => ['My-Bucket'],
            'underscore' => ['my_bucket'],
            'leading hyphen' => ['-bucket'],
            'trailing dot' => ['bucket.'],
            'quote' => ['buck"et'],
            'space' => ['my bucket'],
            'markup' => ['<b>bucket</b>'],
            'slash' => ['a/b/c'],
        ];
    }

    #[DataProvider('invalidBucketProvider')]
    public function testInvalidBucketNamesTheVariable(string $bucket): void
    {
        $this->assertInvalidNaming('S3_BUCKET', ['extensions' => ['mp3']], ['S3_BUCKET' => $bucket]);
    }

    public function testValidBucketNamesAreAccepted(): void
    {
        foreach (['abc', 'my-bucket.v2', str_repeat('a', 63), '1.2.3'] as $name) {
            self::assertSame($name, $this->factory->bucket(['S3_BUCKET' => $name])->bucket);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidRegionProvider(): array
    {
        return [
            'uppercase' => ['US-East-1'],
            'dot' => ['us.east'],
            'slash' => ['us/east'],
            'quote' => ['us"east'],
            'underscore' => ['us_east'],
        ];
    }

    #[DataProvider('invalidRegionProvider')]
    public function testInvalidRegionNamesTheVariable(string $region): void
    {
        $this->assertInvalidNaming(
            'S3_REGION',
            ['extensions' => ['mp3']],
            ['S3_BUCKET' => 'bkt', 'S3_REGION' => $region]
        );
    }

    public function testPlainHttpEndpointIsRejectedExceptForLoopbackHosts(): void
    {
        $remote = ['http://s3.example.com', 'http://192.168.1.5:9000', 'http://10.0.0.1', 'http://localhost.evil.com'];
        foreach ($remote as $url) {
            $this->assertInvalidNaming(
                'S3_ENDPOINT',
                ['extensions' => ['mp3']],
                ['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => $url]
            );
        }

        $loopback = [
            'http://localhost',
            'http://LOCALHOST:9000',
            'http://127.0.0.1:9000',
            'http://127.8.9.10',
            'http://[::1]:9000',
        ];
        foreach ($loopback as $url) {
            self::assertSame($url, $this->factory->bucket(['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => $url])->endpoint);
        }
    }

    public function testHttpsEndpointIsAcceptedForAnyHost(): void
    {
        $result = $this->factory->bucket(['S3_BUCKET' => 'bkt', 'S3_ENDPOINT' => 'https://nyc3.example.com/']);

        self::assertSame('https://nyc3.example.com', $result->endpoint);
    }

    public function testBlockErrorsAreReportedInDocumentedOrderExtensionsFirst(): void
    {
        $this->assertInvalidNaming('s3_offload.extensions', ['extensions' => 'nope', 'public_url' => 'http://x']);
    }

    public function testResultNeverExposesCredentialsThroughVarDump(): void
    {
        $result = $this->factory->bucket([
            'S3_BUCKET' => 'bkt',
            'S3_ACCESS_KEY' => 'AKIA-LEAK-CHECK',
            'S3_SECRET_KEY' => 'SECRET-LEAK-CHECK',
        ]);

        ob_start();
        var_dump($result);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('AKIA-LEAK-CHECK', $dump);
        self::assertStringNotContainsString('SECRET-LEAK-CHECK', $dump);
        self::assertStringNotContainsString('SECRET-LEAK-CHECK', print_r($result, true));
    }
}
