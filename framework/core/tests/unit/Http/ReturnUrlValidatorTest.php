<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Http;

use Flarum\Foundation\Config;
use Flarum\Http\ReturnUrlValidator;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ReturnUrlValidatorTest extends TestCase
{
    protected ReturnUrlValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new ReturnUrlValidator(new Config([
            'url' => 'http://flarum.test',
            'redirectDomains' => ['allowed.example'],
        ]));
    }

    public static function acceptedUrls(): array
    {
        return [
            'forum host with a port, query and fragment' => ['http://flarum.test:8080/d/1?page=2#reply'],
            'configured redirect domain' => ['https://allowed.example/d/1'],
            'percent-encoded characters' => ['http://flarum.test/d%5C1?q=%0A%40%FF'],
            'non-ASCII characters' => ['http://flarum.test/d/1-grüße'],
            'at sign after the host' => ['http://flarum.test?q=@user:1'],
        ];
    }

    #[Test]
    #[DataProvider('acceptedUrls')]
    public function allowed_urls_are_returned_unchanged(string $url)
    {
        $this->assertEquals($url, (string) $this->validator->validate($url));
    }

    public static function refusedUrls(): array
    {
        return [
            'no URL' => [null],
            'other host' => ['https://other.example/d/1'],
            'scheme other than http(s)' => ['ftp://flarum.test/d/1'],
            'relative path' => ['/d/1'],
            'user info' => ['http://user@flarum.test/d/1'],
            'invalid character' => ['http://flarum.test/d\\1'],
        ];
    }

    #[Test]
    #[DataProvider('refusedUrls')]
    public function other_urls_are_refused(?string $url)
    {
        $this->assertNull($this->validator->validate($url));
    }

    #[Test]
    public function sanitize_replaces_a_refused_url_with_the_fallback()
    {
        $this->assertEquals('http://flarum.test', (string) $this->validator->sanitize('/d/1'));
        $this->assertEquals('http://flarum.test/all', (string) $this->validator->sanitize('/d/1', 'http://flarum.test/all'));
    }

    public static function acceptedPaths(): array
    {
        return [
            'query and fragment' => ['/d/1?page=2#reply'],
            'percent-encoded characters' => ['/d%5C1?q=%0A%FF'],
            'non-ASCII characters' => ['/d/1-grüße-日本語'],
            'non-ASCII control character' => ["/d\u{85}1"],
            'space' => ['/d 1'],
            'colon and number at the end' => ['/d:80'],
        ];
    }

    #[Test]
    #[DataProvider('acceptedPaths')]
    public function same_origin_paths_are_returned_unchanged(string $path)
    {
        $this->assertEquals($path, $this->validator->validatePath($path, '/all'));
    }

    public static function refusedPaths(): array
    {
        return [
            'no path' => [null],
            'no leading slash' => ['d/1'],
            'two leading slashes' => ['//other.example/d/1'],
            'scheme separator' => ['/https://other.example/d/1'],
            'backslash after the leading slash' => ['/\\d/1'],
            'backslash further in' => ['/d\\1'],
            'first ASCII control character' => ["/d\x001"],
            'last ASCII control character before the space' => ["/d\x1F1"],
            'delete character' => ["/d\x7F1"],
            'invalid UTF-8' => ["/d\xFF1"],
        ];
    }

    #[Test]
    #[DataProvider('refusedPaths')]
    public function other_paths_are_replaced_with_the_fallback(?string $path)
    {
        $this->assertEquals('/', $this->validator->validatePath($path));
        $this->assertEquals('/all', $this->validator->validatePath($path, '/all'));
    }
}
