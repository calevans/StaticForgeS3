<?php

declare(strict_types=1);

namespace Calevans\StaticForgeS3\Tests\Unit\Build;

use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Build\MediaResolver;
use Calevans\StaticForgeS3\Build\ReferenceRewriter;
use Calevans\StaticForgeS3\Config\OffloadConfig;
use Calevans\StaticForgeS3\Manifest\ManifestEntry;
use Calevans\StaticForgeS3\Manifest\ManifestLocation;
use Calevans\StaticForgeS3\Manifest\MediaManifest;
use Calevans\StaticForgeS3\Tests\TestCase;
use EICC\Utils\Log;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReferenceRewriterTest extends TestCase
{
    private const HASH = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const CDN = 'https://media.example.net';
    private const A = self::CDN . '/assets/a.mp3';
    private const B = self::CDN . '/assets/b.mp4';

    private string $root;
    private string $source;
    private BuildState $state;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sf3-rewriter-' . bin2hex(random_bytes(6));
        $this->source = $this->root . '/content';
        mkdir($this->source, 0755, true);
        $this->state = new BuildState();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->source . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->source);
        rmdir($this->root);
    }

    /**
     * @param list<string> $baseUrls
     * @param list<string> $manifested
     */
    private function rewriter(
        array $baseUrls = ['https://example.com/'],
        array $manifested = ['assets/a.mp3', 'assets/b.mp4', 'assets/my file.mp3'],
        string $publicUrl = self::CDN,
        bool $isDeploy = true,
    ): ReferenceRewriter {
        $config = new OffloadConfig(['mp3', 'mp4'], $publicUrl, '', null);
        $manifest = MediaManifest::load($this->root . '/s3-media.json', new ManifestLocation('b', null, ''));
        foreach ($manifested as $path) {
            $manifest->put($path, new ManifestEntry(1, self::HASH, self::HASH, 'audio/mpeg'));
        }
        $resolver = new MediaResolver(
            $this->source,
            $manifest,
            $config,
            $isDeploy,
            $this->state,
            $this->createStub(Log::class),
        );

        return new ReferenceRewriter($resolver, $baseUrls, $publicUrl);
    }

    /**
     * @param array<array-key, mixed> $metadata
     * @param list<string> $skip
     * @return array<array-key, mixed>
     */
    private function meta(ReferenceRewriter $rewriter, array $metadata, array $skip = []): array
    {
        return $rewriter->rewriteMetadata($metadata, $skip);
    }

    // HTML, matched forms

    /**
     * @return array<string, array{string, string}>
     */
    public static function matchedHtmlProvider(): array
    {
        return [
            'root-relative' => ['<audio src="/assets/a.mp3">', '<audio src="' . self::A . '">'],
            'absolute https under base' => [
                '<audio src="https://example.com/assets/a.mp3">',
                '<audio src="' . self::A . '">',
            ],
            'absolute scheme and host case-insensitive' => [
                '<audio src="HTTPS://EXAMPLE.com/assets/a.mp3">',
                '<audio src="' . self::A . '">',
            ],
            'single quotes' => ["<a href='/assets/a.mp3'>x</a>", "<a href='" . self::A . "'>x</a>"],
            'unquoted attribute' => ['<a href=/assets/a.mp3>x</a>', '<a href=' . self::A . '>x</a>'],
            'query preserved' => [
                '<audio src="/assets/a.mp3?sfcb=123">',
                '<audio src="' . self::A . '?sfcb=123">',
            ],
            'fragment preserved' => ['<a href="/assets/a.mp3#t=5">', '<a href="' . self::A . '#t=5">'],
            'query and fragment preserved' => [
                '<a href="/assets/a.mp3?x=1&amp;y=2#t=5">',
                '<a href="' . self::A . '?x=1&amp;y=2#t=5">',
            ],
            'percent-encoding decoded then re-encoded' => [
                '<a href="/assets/my%20file.mp3">',
                '<a href="' . self::CDN . '/assets/my%20file.mp3">',
            ],
            'srcset with commas' => [
                '<source srcset="/assets/a.mp3 1x, /assets/b.mp4 2x">',
                '<source srcset="' . self::A . ' 1x, ' . self::B . ' 2x">',
            ],
            'srcset with commas and no spaces' => [
                '<source srcset="/assets/a.mp3,/assets/b.mp4">',
                '<source srcset="' . self::A . ',' . self::B . '">',
            ],
            'css url()' => [
                'x{background:url(/assets/a.mp3)}',
                'x{background:url(' . self::A . ')}',
            ],
            'markdown-style link' => ['[play](/assets/a.mp3)', '[play](' . self::A . ')'],
            'multiple on one line' => [
                '<a href="/assets/a.mp3">a</a><a href="/assets/b.mp4">b</a>',
                '<a href="' . self::A . '">a</a><a href="' . self::B . '">b</a>',
            ],
        ];
    }

    #[DataProvider('matchedHtmlProvider')]
    public function testRewriteHtmlRewritesMatchedForms(string $html, string $expected): void
    {
        self::assertSame($expected, $this->rewriter()->rewriteHtml($html));
    }

    public function testRewriteHtmlMatchesAbsoluteUrlsUnderEachOfTwoBaseUrls(): void
    {
        $rewriter = $this->rewriter(['https://example.com/', 'https://upload.example.org/']);

        self::assertSame(
            '<a href="' . self::A . '"><a href="' . self::B . '"><a href="' . self::A . '">',
            $rewriter->rewriteHtml(
                '<a href="https://example.com/assets/a.mp3">'
                . '<a href="https://upload.example.org/assets/b.mp4">'
                . '<a href="/assets/a.mp3">'
            )
        );
    }

    public function testRewriteHtmlWithNoBaseUrlsStillRewritesRootRelativeReferences(): void
    {
        $rewriter = $this->rewriter([]);

        self::assertSame(
            '<a href="' . self::A . '"><a href="https://example.com/assets/a.mp3">',
            $rewriter->rewriteHtml('<a href="/assets/a.mp3"><a href="https://example.com/assets/a.mp3">')
        );
    }

    public function testRewriteHtmlWithSubPathBaseRequiresPathInRootRelativeForm(): void
    {
        $rewriter = $this->rewriter(['https://example.com/sub/']);

        self::assertSame(
            '<a href="' . self::A . '"><a href="' . self::A . '">',
            $rewriter->rewriteHtml('<a href="/sub/assets/a.mp3"><a href="https://example.com/sub/assets/a.mp3">')
        );
        self::assertSame('<a href="/assets/a.mp3">', $rewriter->rewriteHtml('<a href="/assets/a.mp3">'));
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteHtmlWithSubPathBaseDoesNotReadSubSegmentAsPartOfThePath(): void
    {
        $rewriter = $this->rewriter(
            ['https://example.com/sub/', 'https://example.com/'],
            ['assets/a.mp3', 'sub/assets/a.mp3']
        );

        self::assertSame('<a href="' . self::A . '">', $rewriter->rewriteHtml('<a href="/sub/assets/a.mp3">'));
    }

    // HTML, not matched

    /**
     * @return array<string, array{string}>
     */
    public static function unmatchedHtmlProvider(): array
    {
        return [
            'scheme-relative' => ['<a href="//example.com/assets/a.mp3">'],
            'scheme-relative other host' => ['<a href="//cdn.other.com/assets/a.mp3">'],
            'other host' => ['<a href="https://other.example.org/assets/a.mp3">'],
            'lookalike host suffix' => ['<a href="https://example.com.evil.test/assets/a.mp3">'],
            'lookalike host prefix' => ['<a href="https://evil-example.com/assets/a.mp3">'],
            'parent-relative' => ['<a href="../assets/a.mp3">'],
            'dot-relative' => ['<a href="./assets/a.mp3">'],
            'document-relative' => ['<a href="assets/a.mp3">'],
            'non-designated extension' => ['<img src="/assets/pic.jpg">'],
            'plain text without references' => ['<p>no media here</p>'],
        ];
    }

    #[DataProvider('unmatchedHtmlProvider')]
    public function testRewriteHtmlLeavesUnmatchedFormsUntouched(string $html): void
    {
        self::assertSame($html, $this->rewriter()->rewriteHtml($html));
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteHtmlLeavesUntouchedBytesUntouched(): void
    {
        $html = "<p>caf\u{e9}  \t\n<a href=\"/assets/a.mp3\">x</a>\x00</p>";

        self::assertSame(str_replace('/assets/a.mp3', self::A, $html), $this->rewriter()->rewriteHtml($html));
    }

    public function testRewriteHtmlIsIdempotent(): void
    {
        $rewriter = $this->rewriter();
        $html = '<a href="/assets/a.mp3?x=1">a</a><a href="https://example.com/assets/b.mp4">b</a>';

        $once = $rewriter->rewriteHtml($html);

        self::assertSame($once, $rewriter->rewriteHtml($once));
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteHtmlIsIdempotentWhenPublicUrlIsOnTheSitesOwnHost(): void
    {
        $rewriter = $this->rewriter(
            ['https://example.com/'],
            ['assets/a.mp3', 'assets/b.mp4'],
            'https://example.com/media'
        );
        $html = '<audio src="/assets/a.mp3"><audio src="https://example.com/assets/b.mp4?x=1#t=2">';

        $once = $rewriter->rewriteHtml($html);
        $twice = $rewriter->rewriteHtml($once);

        self::assertSame(
            '<audio src="https://example.com/media/assets/a.mp3">'
            . '<audio src="https://example.com/media/assets/b.mp4?x=1#t=2">',
            $once
        );
        self::assertSame($once, $twice);
        self::assertSame([], $this->state->unresolved());
        self::assertSame([], $this->state->promised());
    }

    public function testRewriteHtmlDoesNotReResolveAPublicUrlOnTheSitesOwnHostForUnmanifestedPaths(): void
    {
        $rewriter = $this->rewriter(['https://example.com/'], [], 'https://example.com/media');
        $html = '<audio src="https://example.com/media/assets/ghost.mp3">';

        self::assertSame($html, $rewriter->rewriteHtml($html));
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteHtmlStillRewritesSiblingPathsNextToThePublicUrlPrefix(): void
    {
        $rewriter = $this->rewriter(['https://example.com/'], ['assets/a.mp3'], 'https://example.com/media');

        self::assertSame(
            '<a href="https://example.com/media/assets/a.mp3">',
            $rewriter->rewriteHtml('<a href="https://example.com/assets/a.mp3">')
        );
    }

    public function testRewriteHtmlRewritesJsonEscapedPathsAndKeepsThemEscaped(): void
    {
        $rewriter = $this->rewriter();
        $html = '<script type="application/ld+json">{"logo":"\/assets\/a.mp3",'
            . '"url":"https:\/\/example.com\/assets\/b.mp4","home":"https:\/\/example.com\/"}</script>';

        $once = $rewriter->rewriteHtml($html);

        self::assertSame(
            '<script type="application/ld+json">{"logo":"' . str_replace('/', '\/', self::A) . '",'
                . '"url":"' . str_replace('/', '\/', self::B) . '","home":"https:\/\/example.com\/"}</script>',
            $once,
        );
        self::assertSame($once, $rewriter->rewriteHtml($once));
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteHtmlSurvivesALongJsonEscapedRunSuchAsAnInlineBase64Image(): void
    {
        $html = '<script type="application/json">' . json_encode(['img' => '/9j/' . str_repeat('AbC/', 50000)])
            . '</script><a href="/assets/a.mp3">';

        self::assertStringEndsWith('<a href="' . self::A . '">', $this->rewriter()->rewriteHtml($html));
    }

    public function testRewriteHtmlRewritesJsonEscapedPathsUnderASubPathBase(): void
    {
        $rewriter = $this->rewriter(['https://example.com/sub/']);
        $html = '{"a":"\/sub\/assets\/a.mp3","b":"HTTPS:\/\/EXAMPLE.COM\/sub\/assets\/b.mp4?v=1"}';

        self::assertSame(
            '{"a":"' . str_replace('/', '\/', self::A) . '","b":"' . str_replace('/', '\/', self::B) . '?v=1"}',
            $rewriter->rewriteHtml($html),
        );
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteHtmlIsIdempotentForJsonEscapedPathsWhenPublicUrlIsOnTheSitesOwnHost(): void
    {
        $rewriter = $this->rewriter(['https://example.com/'], ['assets/a.mp3'], 'https://example.com/media');

        $once = $rewriter->rewriteHtml('{"a":"\/assets\/a.mp3"}');

        self::assertSame('{"a":"https:\/\/example.com\/media\/assets\/a.mp3"}', $once);
        self::assertSame($once, $rewriter->rewriteHtml($once));
        self::assertSame($once, $rewriter->rewriteHtml($once, quiet: true));
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteHtmlQuietlyRewritesJsonEscapedPathsAndLeavesUnknownOnesUnrecorded(): void
    {
        self::assertSame(
            '{"a":"' . str_replace('/', '\/', self::A) . '","g":"\/assets\/ghost.mp3"}',
            $this->rewriter()->rewriteHtml('{"a":"\/assets\/a.mp3","g":"\/assets\/ghost.mp3"}', quiet: true),
        );
        self::assertSame([], $this->state->unresolved());
    }
    public function testRewriteHtmlDoesNotReadTheTailOfAJsonEscapedPathAsARootRelativePath(): void
    {
        $html = '{"logo":"\/assets\/ghost.mp3"}';

        self::assertSame($html, $this->rewriter()->rewriteHtml($html));
        self::assertSame(['assets/ghost.mp3'], $this->state->unresolved());
    }

    public function testRewriteHtmlLeavesUnresolvableMatchesInPlaceAndRecordsThem(): void
    {
        $html = '<a href="/assets/ghost.mp3">';

        self::assertSame($html, $this->rewriter()->rewriteHtml($html));
        self::assertSame(['assets/ghost.mp3'], $this->state->unresolved());
    }

    public function testRewriteHtmlLeavesLocalPreviewReferencesInNormalBuildWhenSourceExists(): void
    {
        file_put_contents($this->source . '/a.mp3', 'x');
        $rewriter = $this->rewriter(['https://example.com/'], ['a.mp3'], self::CDN, false);

        self::assertSame('<a href="/a.mp3">', $rewriter->rewriteHtml('<a href="/a.mp3">'));
    }

    // Metadata, URL mode

    public function testRewriteMetadataRewritesWholeStringValues(): void
    {
        $result = $this->meta($this->rewriter(), [
            'image' => '/assets/a.mp3',
            'abs' => 'https://example.com/assets/b.mp4',
            'title' => 'Hello',
        ]);

        self::assertSame(['image' => self::A, 'abs' => self::B, 'title' => 'Hello'], $result);
    }

    public function testRewriteMetadataKeepsQueryAndFragment(): void
    {
        $result = $this->meta($this->rewriter(), [
            'a' => '/assets/a.mp3?sfcb=9',
            'b' => 'https://example.com/assets/b.mp4?x=1#t=2',
            'c' => '/assets/a.mp3#frag',
        ]);

        self::assertSame(
            ['a' => self::A . '?sfcb=9', 'b' => self::B . '?x=1#t=2', 'c' => self::A . '#frag'],
            $result
        );
    }

    public function testRewriteMetadataDecodesPercentEncoding(): void
    {
        $result = $this->meta($this->rewriter(), ['a' => '/assets/my%20file.mp3']);

        self::assertSame(['a' => self::CDN . '/assets/my%20file.mp3'], $result);
    }

    public function testRewriteMetadataDoesNotRewriteReferencesEmbeddedInLongerStrings(): void
    {
        $input = ['summary' => 'Listen at /assets/a.mp3 now', 'html' => '<a href="/assets/a.mp3">x</a>'];

        self::assertSame($input, $this->meta($this->rewriter(), $input));
    }

    public function testRewriteMetadataWalksNestedArrays(): void
    {
        $result = $this->meta($this->rewriter(), [
            'enclosures' => [
                ['url' => '/assets/a.mp3', 'length' => 5],
                ['url' => 'https://example.com/assets/b.mp4', 'deep' => ['x' => '/assets/a.mp3']],
            ],
        ]);

        self::assertSame(
            [
                'enclosures' => [
                    ['url' => self::A, 'length' => 5],
                    ['url' => self::B, 'deep' => ['x' => self::A]],
                ],
            ],
            $result
        );
    }

    public function testRewriteMetadataLeavesNonStringValuesAlone(): void
    {
        $input = ['n' => 5, 'f' => 1.5, 'b' => true, 'z' => null, 'list' => [1, null, false]];

        self::assertSame($input, $this->meta($this->rewriter(), $input));
    }

    public function testRewriteMetadataPreservesKeysAndOrder(): void
    {
        $result = $this->meta($this->rewriter(), ['z' => '/assets/a.mp3', 'a' => 'x', 5 => 'y']);

        self::assertSame(['z', 'a', 5], array_keys($result));
    }

    public function testRewriteMetadataSkipsTheGivenTopLevelKeysOnly(): void
    {
        $result = $this->meta(
            $this->rewriter(),
            [
                'audio_file' => '/assets/a.mp3',
                'image' => '/assets/b.mp4',
                'nested' => ['audio_file' => '/assets/a.mp3'],
            ],
            ['audio_file'],
        );

        self::assertSame('/assets/a.mp3', $result['audio_file']);
        self::assertSame(self::B, $result['image']);
        self::assertSame(['audio_file' => self::A], $result['nested']);
    }
    public function testRewriteMetadataIsIdempotent(): void
    {
        $rewriter = $this->rewriter();
        $once = $this->meta($rewriter, [
            'a' => '/assets/a.mp3?x=1',
            'n' => ['b' => 'https://example.com/assets/b.mp4'],
        ]);

        self::assertSame($once, $this->meta($rewriter, $once));
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteMetadataIsIdempotentWhenPublicUrlIsOnTheSitesOwnHost(): void
    {
        $rewriter = $this->rewriter(['https://example.com/'], ['assets/a.mp3'], 'https://example.com/media');

        $once = $this->meta($rewriter, ['a' => '/assets/a.mp3?x=1', 'b' => 'https://example.com/assets/a.mp3']);

        self::assertSame(
            ['a' => 'https://example.com/media/assets/a.mp3?x=1', 'b' => 'https://example.com/media/assets/a.mp3'],
            $once
        );
        self::assertSame($once, $this->meta($rewriter, $once));
        self::assertSame([], $this->state->unresolved());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unmatchedValueProvider(): array
    {
        return [
            'scheme-relative' => ['//example.com/assets/a.mp3'],
            'other host' => ['https://other.example.org/assets/a.mp3'],
            'parent-relative' => ['../assets/a.mp3'],
            'document-relative' => ['assets/a.mp3'],
            'empty' => [''],
        ];
    }

    #[DataProvider('unmatchedValueProvider')]
    public function testRewriteMetadataLeavesUnmatchedValuesAlone(string $value): void
    {
        self::assertSame(['k' => $value], $this->meta($this->rewriter(), ['k' => $value]));
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteMetadataWithSubPathBase(): void
    {
        $rewriter = $this->rewriter(['https://example.com/sub/']);

        self::assertSame(
            ['a' => self::A, 'b' => self::A, 'c' => '/assets/a.mp3'],
            $this->meta($rewriter, [
                'a' => '/sub/assets/a.mp3',
                'b' => 'https://example.com/sub/assets/a.mp3',
                'c' => '/assets/a.mp3',
            ])
        );
    }

    // Path mode

    /**
     * @return array<string, array{string, string}>
     */
    public static function pathModeProvider(): array
    {
        return [
            'bare path' => ['assets/a.mp3', self::A],
            'leading slash stripped' => ['/assets/a.mp3', self::A],
            'many leading slashes stripped' => ['///assets/a.mp3', self::A],
            'no percent-decoding of encoded space' => ['assets/my%20file.mp3', 'assets/my%20file.mp3'],
            'literal space is the manifest key' => ['assets/my file.mp3', self::CDN . '/assets/my%20file.mp3'],
            'absolute https left alone' => ['https://example.com/assets/a.mp3', 'https://example.com/assets/a.mp3'],
            'absolute http left alone' => ['http://example.com/assets/a.mp3', 'http://example.com/assets/a.mp3'],
            'absolute scheme case-insensitive' => [
                'HTTPS://example.com/assets/a.mp3',
                'HTTPS://example.com/assets/a.mp3',
            ],
            'empty' => ['', ''],
            'slash only' => ['/', '/'],
            'non-designated' => ['assets/pic.jpg', 'assets/pic.jpg'],
        ];
    }

    #[DataProvider('pathModeProvider')]
    public function testRewriteMediaPathFollowsPathModeRules(string $value, string $expected): void
    {
        self::assertSame($expected, $this->rewriter()->rewriteMediaPath($value));
    }

    public function testRewriteMediaPathIgnoresBasePathOfTheSite(): void
    {
        $rewriter = $this->rewriter(['https://example.com/sub/'], ['assets/a.mp3', 'sub/assets/a.mp3']);

        self::assertSame(self::CDN . '/sub/assets/a.mp3', $rewriter->rewriteMediaPath('/sub/assets/a.mp3'));
        self::assertSame(self::A, $rewriter->rewriteMediaPath('assets/a.mp3'));
    }

    public function testRewriteMediaPathDoesNotMatchBaseUrlHosts(): void
    {
        $value = 'https://example.com/assets/a.mp3';

        self::assertSame($value, $this->rewriter()->rewriteMediaPath($value));
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteMediaPathRecordsPromisedForNewFilesInDeploy(): void
    {
        file_put_contents($this->source . '/new.mp3', 'x');
        $rewriter = $this->rewriter(['https://example.com/'], []);

        self::assertSame(self::CDN . '/new.mp3', $rewriter->rewriteMediaPath('/new.mp3'));
        self::assertSame(['new.mp3'], $this->state->promised());
    }

    public function testRewriteMediaPathRecordsUnresolvedForMissingFiles(): void
    {
        self::assertSame('ghost.mp3', $this->rewriter()->rewriteMediaPath('ghost.mp3'));
        self::assertSame(['ghost.mp3'], $this->state->unresolved());
    }

    // Evicted path: rows 1-2 only

    public function testRewriteEvictedPathResolvesManifestedPathsWithMissingSource(): void
    {
        $rewriter = $this->rewriter(['https://example.com/'], ['assets/a.mp3'], self::CDN, false);

        self::assertSame(self::A, $rewriter->rewriteEvictedPath('/assets/a.mp3'));
        self::assertSame(self::A, $rewriter->rewriteEvictedPath('assets/a.mp3'));
    }

    public function testRewriteEvictedPathKeepsLocalPreviewWhenSourceExistsInNormalBuild(): void
    {
        file_put_contents($this->source . '/a.mp3', 'x');
        $rewriter = $this->rewriter(['https://example.com/'], ['a.mp3'], self::CDN, false);

        self::assertSame('a.mp3', $rewriter->rewriteEvictedPath('a.mp3'));
    }

    public function testRewriteEvictedPathIgnoresUnmanifestedFilesAndRecordsNothing(): void
    {
        file_put_contents($this->source . '/new.mp3', 'x');
        $rewriter = $this->rewriter(['https://example.com/'], []);

        self::assertSame('new.mp3', $rewriter->rewriteEvictedPath('new.mp3'));
        self::assertSame('ghost.mp3', $rewriter->rewriteEvictedPath('ghost.mp3'));
        self::assertSame([], $this->state->promised());
        self::assertSame([], $this->state->unresolved());
    }

    public function testRewriteEvictedPathLeavesAbsoluteUrlsAndEmptyValuesAlone(): void
    {
        $rewriter = $this->rewriter();

        $url = 'https://example.com/assets/a.mp3';

        self::assertSame($url, $rewriter->rewriteEvictedPath($url));
        self::assertSame('', $rewriter->rewriteEvictedPath(''));
        self::assertSame('/', $rewriter->rewriteEvictedPath('/'));
    }

    public function testRewriteEvictedPathDoesNotDecodePercentEncoding(): void
    {
        self::assertSame('assets/my%20file.mp3', $this->rewriter()->rewriteEvictedPath('assets/my%20file.mp3'));
    }
}
