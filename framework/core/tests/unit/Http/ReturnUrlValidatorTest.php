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
use Laminas\Diactoros\Response\RedirectResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ReturnUrlValidatorTest extends TestCase
{
    protected function validator(?array $config = null): ReturnUrlValidator
    {
        return new ReturnUrlValidator(new Config(array_merge([
            'url' => 'http://flarum.test'
        ], $config ?? [])));
    }

    #[Test]
    public function allowed_hosts_default_to_the_forum_host()
    {
        $this->assertEquals(['flarum.test'], $this->validator()->allowedHosts());
    }

    #[Test]
    public function allowed_hosts_include_configured_redirect_domains()
    {
        $hosts = $this->validator(['redirectDomains' => ['idp.example', 'app.example']])->allowedHosts();

        $this->assertEquals(['flarum.test', 'idp.example', 'app.example'], $hosts);
    }

    #[Test]
    public function urls_on_the_forum_host_are_accepted()
    {
        $uri = $this->validator()->validate('http://flarum.test/d/1-hello');

        $this->assertEquals('http://flarum.test/d/1-hello', (string) $uri);
    }

    #[Test]
    public function urls_on_a_configured_redirect_domain_are_accepted()
    {
        $uri = $this->validator(['redirectDomains' => ['idp.example']])
            ->validate('https://idp.example/logout?next=1');

        $this->assertEquals('https://idp.example/logout?next=1', (string) $uri);
    }

    #[Test]
    public function urls_on_any_other_host_are_rejected()
    {
        $this->assertNull($this->validator()->validate('https://evil.example/steal'));
    }

    #[Test]
    public function urls_with_a_scheme_other_than_http_or_https_are_rejected()
    {
        $validator = $this->validator();

        $this->assertNull($validator->validate('ftp://flarum.test/d/1'));
        $this->assertNull($validator->validate('javascript://flarum.test/%0Aalert(1)'));
        $this->assertNull($validator->validate('javascript:alert(1)'));
        $this->assertNotNull($validator->validate('HTTPS://flarum.test/d/1'));
    }

    #[Test]
    public function relative_paths_are_rejected_by_validate()
    {
        $this->assertNull($this->validator()->validate('/d/1-hello'));
    }

    #[Test]
    public function unparseable_and_empty_urls_are_rejected()
    {
        $this->assertNull($this->validator()->validate('http://'));
        $this->assertNull($this->validator()->validate(''));
        $this->assertNull($this->validator()->validate(null));
    }

    public static function urlsWithInvalidCharacters(): array
    {
        return [
            'backslash' => ['http://flarum.test/d\\1'],
            'null byte' => ["http://flarum.test/d\x001"],
            'tab' => ["http://flarum.test/d\t1"],
            'line break' => ["http://flarum.test/d\r\n1"],
            'unit separator' => ["http://flarum.test/d\x1F1"],
            'delete character' => ["http://flarum.test/d\x7F1"],
            'byte that UTF-8 never uses' => ["http://flarum.test/d\xFF1"],
            'cut off UTF-8 character' => ["http://flarum.test/caf\xC3"],
        ];
    }

    #[Test]
    #[DataProvider('urlsWithInvalidCharacters')]
    public function urls_with_a_backslash_ascii_control_character_or_invalid_utf8_are_rejected(string $url)
    {
        $this->assertNull($this->validator()->validate($url));
    }

    public static function urlsWithUserInfo(): array
    {
        return [
            'user on the forum host' => ['http://user@flarum.test/'],
            'user and password on the forum host' => ['http://user:password@flarum.test/'],
            'password only on the forum host' => ['http://:password@flarum.test/'],
            'user on a redirect domain' => ['https://user@idp.example/'],
        ];
    }

    #[Test]
    #[DataProvider('urlsWithUserInfo')]
    public function urls_with_user_info_are_rejected(string $url)
    {
        $this->assertNull($this->validator(['redirectDomains' => ['idp.example']])->validate($url));
    }

    public static function ordinaryUrls(): array
    {
        return [
            'port, query and fragment' => ['http://flarum.test:8080/d/1-hello?page=2&sort=new#reply'],
            'redirect domain with a port' => ['https://idp.example:8443/logout?next=1#done'],
            'percent-encoded characters in the path' => ['http://flarum.test/a%5Cb%0Ac%40d%20e%FF'],
            'percent-encoded characters in the query' => ['http://flarum.test/?q=a%5Cb%0Ac%40d%20e%FF'],
            'non-ASCII characters' => ['http://flarum.test/d/1-grüße?q=é#ü'],
            'at sign and colon in the path' => ['http://flarum.test/u/@user:1'],
            'at sign and colon in the query' => ['http://flarum.test/?q=@user:1'],
            'at sign and colon in the fragment' => ['http://flarum.test/#@user:1'],
            'at sign and colon in the query without a path' => ['http://flarum.test?q=@user:1'],
        ];
    }

    #[Test]
    #[DataProvider('ordinaryUrls')]
    public function ordinary_urls_are_returned_unchanged(string $url)
    {
        $this->assertEquals($url, (string) $this->validator(['redirectDomains' => ['idp.example']])->validate($url));
    }

    #[Test]
    public function sanitize_falls_back_to_the_forum_url()
    {
        $this->assertEquals(
            'http://flarum.test',
            (string) $this->validator()->sanitize('https://evil.example')
        );
    }

    #[Test]
    public function sanitize_honours_an_explicit_fallback()
    {
        $this->assertEquals(
            'http://flarum.test/base',
            (string) $this->validator()->sanitize('https://evil.example', 'http://flarum.test/base')
        );
    }

    #[Test]
    public function same_origin_paths_are_accepted_by_validate_path()
    {
        $validator = $this->validator();

        $this->assertEquals('/', $validator->validatePath('/'));
        $this->assertEquals('/d/1-hello', $validator->validatePath('/d/1-hello'));
        $this->assertEquals('/d/1?page=2', $validator->validatePath('/d/1?page=2'));
    }

    #[Test]
    public function off_origin_paths_are_rejected_by_validate_path()
    {
        $validator = $this->validator();

        $this->assertEquals('/', $validator->validatePath('//evil.example'));
        $this->assertEquals('/', $validator->validatePath('https://evil.example'));
        $this->assertEquals('/', $validator->validatePath('d/1-hello'));
        $this->assertEquals('/', $validator->validatePath("/d/1\r\nLocation: https://evil.example"));
        $this->assertEquals('/', $validator->validatePath(''));
        $this->assertEquals('/', $validator->validatePath(null));
    }

    #[Test]
    public function paths_containing_a_backslash_are_rejected_by_validate_path()
    {
        $validator = $this->validator();

        $this->assertEquals('/', $validator->validatePath('/\\evil.example'));
        $this->assertEquals('/', $validator->validatePath('/\\/evil.example'));
        $this->assertEquals('/', $validator->validatePath('/\\\\evil.example'));
        $this->assertEquals('/', $validator->validatePath('/d/1\\hello'));
    }

    public static function invalidUtf8Paths(): array
    {
        return [
            'byte that UTF-8 never uses' => ["/\xFF"],
            'cut off character' => ["/caf\xC3"],
            'invalid byte in the query' => ["/d/1?q=\xE9"],
        ];
    }

    #[Test]
    #[DataProvider('invalidUtf8Paths')]
    public function paths_that_are_not_valid_utf8_are_rejected_by_validate_path(string $path)
    {
        $this->assertEquals('/', $this->validator()->validatePath($path));
    }

    public static function unusualPaths(): array
    {
        return [
            'non-ASCII characters' => ['/d/1-grüße-日本語?q=é#ü'],
            'four-byte character' => ['/😀'],
            'unicode line separator' => ["/a\u{2028}b"],
            'C1 control character' => ["/a\u{85}b"],
            'space' => ['/a b'],
            'percent-encoded invalid UTF-8' => ['/%FF'],
            'incomplete percent-encoding' => ['/%'],
            'port-like suffix' => ['/a:80'],
            'port zero' => ['/:0'],
            'port out of range' => ['/a:99999'],
        ];
    }

    #[Test]
    #[DataProvider('unusualPaths')]
    public function unusual_paths_are_returned_unchanged_by_validate_path(string $path)
    {
        $this->assertEquals($path, $this->validator()->validatePath($path));
    }

    public static function singleBytePaths(): iterable
    {
        foreach (range(0x00, 0xFF) as $byte) {
            yield sprintf('byte %02X', $byte) => ['/'.chr($byte)];
        }
    }

    #[Test]
    #[DataProvider('invalidUtf8Paths')]
    #[DataProvider('unusualPaths')]
    #[DataProvider('singleBytePaths')]
    public function whatever_validate_path_returns_can_be_redirected_to(string $path)
    {
        $response = new RedirectResponse($this->validator()->validatePath($path));

        $this->assertTrue($response->hasHeader('Location'));
    }

    #[Test]
    public function validate_path_honours_an_explicit_fallback()
    {
        $this->assertEquals('/all', $this->validator()->validatePath('https://evil.example', '/all'));
    }
}
