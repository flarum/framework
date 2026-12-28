<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Api;

use Closure;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\UserResource;
use Flarum\Testing\unit\TestCase;
use Flarum\Tests\fixtures\AnimatedImages;
use Flarum\User\AvatarUploader;
use Flarum\User\AvatarValidator;
use Flarum\User\User;
use Illuminate\Container\Container;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

require_once __DIR__.'/../../fixtures/AnimatedImages.php';

class AvatarUrlFetchTest extends TestCase
{
    public static function responses(): array
    {
        return [
            'uppercase host' => ['200 OK', 'avatar', 'avatar', 'AVATAR-FETCH.INVALID'],
            'proxy bypass' => ['200 OK', 'avatar', 'direct', 'avatar-fetch.invalid', true, true],
            'lowercase proxy bypass' => ['200 OK', 'avatar', 'direct', 'avatar-fetch.invalid', true, true, true],
            'lowercase configured proxy' => ['200 OK', 'avatar', 'proxied', 'avatar-fetch.invalid', true, false, true],
            'configured proxy' => ['200 OK', 'avatar', 'proxied', 'avatar-fetch.invalid', true],
            'IPv4 literal' => ['200 OK', 'avatar', 'avatar', '127.0.0.1'],
            'hostname resolving to IPv6' => ['200 OK', 'avatar', 'avatar', 'avatar-fetch.invalid', false, false, false, '::1'],
            'IPv6 literal' => ['200 OK', 'avatar', 'avatar', '[::1]'],
            'trailing dot host' => ['200 OK', 'avatar', 'avatar', 'avatar-fetch.invalid.'],
            'small body' => ['200 OK', 'avatar', 'avatar'],
            'exact size limit' => ['200 OK', str_repeat('a', 1024), str_repeat('a', 1024)],
            'oversized body without content length' => ['200 OK', str_repeat('a', 65536), null],
            'redirect' => ['302 Found', '', null],
        ];
    }

    #[Test]
    #[DataProvider('responses')]
    public function it_pins_direct_connections_and_honors_configured_proxies(string $status, string $body, ?string $expected, string $host = 'avatar-fetch.invalid', bool $proxy = false, bool $bypassProxy = false, bool $lowercaseProxy = false, string $resolvedIp = '127.0.0.1'): void
    {
        if (! extension_loaded('curl') || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Requires cURL, pcntl and posix for a local HTTP server.');
        }

        $listen = $host === '[::1]' || $resolvedIp === '::1' ? '[::1]' : '127.0.0.1';
        $server = @stream_socket_server("tcp://$listen:0", $errno, $error);

        if ($server === false && $listen === '[::1]') {
            $this->markTestSkipped('IPv6 loopback is unavailable: '.$error);
        }

        $this->assertIsResource($server, $error);
        $address = stream_socket_get_name($server, false);
        $port = substr($address, strrpos($address, ':') + 1);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);

        if ($pid === 0) {
            $connection = stream_socket_accept($server, 10);

            if ($connection) {
                $requestLine = fgets($connection);

                if ($proxy) {
                    $body = str_starts_with($requestLine, 'GET http://avatar-fetch.invalid:') ? 'proxied' : 'direct';
                }

                while (($line = fgets($connection)) !== false && trim($line) !== '') {
                    // Consume the request headers.
                }

                @fwrite($connection, "HTTP/1.1 $status\r\nConnection: close\r\nLocation: http://avatar-fetch.invalid:$port/redirected\r\n\r\n".$body);
                fclose($connection);
            }

            // If redirects are mistakenly enabled, answer the second request
            // successfully so the test fails instead of passing on a timeout.
            if (str_starts_with($status, '302') && ($connection = stream_socket_accept($server, 10))) {
                while (($line = fgets($connection)) !== false && trim($line) !== '') {
                }

                @fwrite($connection, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nredirected");
                fclose($connection);
            }

            fclose($server);
            exit(0);
        }

        $restoreProxies = $this->clearProxies();

        if ($proxy) {
            putenv("http_proxy=http://127.0.0.1:$port");

            if (! $lowercaseProxy) {
                putenv("HTTP_PROXY=http://127.0.0.1:$port");
                $_SERVER['HTTP_PROXY'] = $_SERVER['http_proxy'] = "http://127.0.0.1:$port";
            }
        }

        if ($bypassProxy) {
            putenv('no_proxy='.$host);

            if (! $lowercaseProxy) {
                putenv('NO_PROXY='.$host);
                $_SERVER['NO_PROXY'] = $_SERVER['no_proxy'] = $host;
            }
        }

        try {
            // Simulate a checked DNS answer without depending on external DNS.
            // Direct connections need CURLOPT_RESOLVE; proxied requests must
            // use the configured proxy instead.
            $resource = (new ReflectionClass(PinnedAvatarResource::class))->newInstanceWithoutConstructor();
            $resource->resolvedIp = $resolvedIp;
            $validator = $this->createStub(AvatarValidator::class);
            $validator->method('getMaxSize')->willReturn(1);
            (new ReflectionProperty(UserResource::class, 'imageValidator'))->setValue($resource, $validator);

            $result = (new ReflectionMethod(UserResource::class, 'retrieveAvatarFromUrl'))
                ->invoke($resource, "http://$host:$port/avatar");

            $this->assertSame($expected, $result);
        } finally {
            $restoreProxies();
            fclose($server);
            posix_kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
        }
    }

    #[Test]
    public function it_logs_why_it_skips_the_download_without_curl(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('cURL'));

        $container = new Container();
        $container->instance(LoggerInterface::class, $logger);
        $api = $this->createStub(JsonApi::class);
        $api->method('getContainer')->willReturn($container);

        $resource = (new ReflectionClass(CurlUnavailableAvatarResource::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(UserResource::class, 'api'))->setValue($resource, $api);

        $result = (new ReflectionMethod(UserResource::class, 'retrieveAvatarFromUrl'))
            ->invoke($resource, 'https://avatar-fetch.invalid/avatar');

        $this->assertNull($result);
    }

    #[Test]
    public function it_logs_and_skips_the_download_when_the_host_resolves_to_no_allowed_address(): void
    {
        if (! extension_loaded('curl')) {
            $this->markTestSkipped('Requires cURL; the no-curl guard runs first.');
        }

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('did not resolve'));

        $container = new Container();
        $container->instance(LoggerInterface::class, $logger);
        $api = $this->createStub(JsonApi::class);
        $api->method('getContainer')->willReturn($container);

        $resource = (new ReflectionClass(PinnedAvatarResource::class))->newInstanceWithoutConstructor();
        $resource->resolvedIp = null;
        (new ReflectionProperty(UserResource::class, 'api'))->setValue($resource, $api);

        $result = (new ReflectionMethod(UserResource::class, 'retrieveAvatarFromUrl'))
            ->invoke($resource, 'https://avatar-fetch.invalid/avatar');

        $this->assertNull($result);
    }

    #[Test]
    #[DataProvider('pictures')]
    public function it_counts_every_frame_towards_the_maximum_resolution(bool $expected, string $contents): void
    {
        $validator = $this->createStub(AvatarValidator::class);
        $validator->method('getMaxResolution')->willReturn(1_000_000);

        $resource = (new ReflectionClass(UserResource::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(UserResource::class, 'imageValidator'))->setValue($resource, $validator);

        $this->assertSame($expected, (new ReflectionMethod(UserResource::class, 'withinMaxResolution'))->invoke($resource, $contents));
    }

    public static function pictures(): array
    {
        return [
            'still image at the limit' => [true, AnimatedImages::gif(1000, 1000, 1)],
            'still image over the limit' => [false, AnimatedImages::gif(1001, 1000, 1)],
            'animation at the limit' => [true, AnimatedImages::gif(500, 500, 4)],
            'animation over the limit' => [false, AnimatedImages::gif(500, 500, 5)],
            'not an image' => [false, 'not an image'],
        ];
    }

    public static function undecodableAvatars(): array
    {
        $assets = __DIR__.'/../../fixtures/assets/';
        $reserved = file_get_contents($assets.'reserved-disposal-method.gif');

        return [
            'reserved disposal method' => [$reserved],
            'animation without graphic control extensions' => [file_get_contents($assets.'no-graphic-control-extension.gif')],
            'truncated GIF' => [substr($reserved, 0, 20)],
        ];
    }

    #[Test]
    #[DataProvider('undecodableAvatars')]
    public function it_logs_and_skips_an_avatar_that_cannot_be_decoded(string $avatar): void
    {
        $uploader = $this->createMock(AvatarUploader::class);
        $uploader->expects($this->never())->method('upload');
        $uploader->expects($this->never())->method('uploadPresized');

        $this->uploadFromLocalServer(['/1x' => $avatar], $uploader);
    }

    #[Test]
    public function it_does_not_decode_an_avatar_of_a_type_that_cannot_be_uploaded(): void
    {
        $uploader = $this->createMock(AvatarUploader::class);
        $uploader->expects($this->never())->method('upload');
        $uploader->expects($this->never())->method('uploadPresized');

        $this->uploadFromLocalServer(['/1x' => AnimatedImages::tiff(3)], $uploader, undecodable: 0);
    }

    #[Test]
    #[DataProvider('undecodableAvatars')]
    public function it_keeps_the_avatar_when_only_a_hidpi_variant_cannot_be_decoded(string $avatar): void
    {
        $uploader = $this->createMock(AvatarUploader::class);
        $uploader->expects($this->once())->method('uploadPresized')->with(
            $this->isInstanceOf(User::class),
            $this->isInstanceOf(ImageInterface::class),
            $this->isNull(),
            $this->isNull()
        );

        $this->uploadFromLocalServer([
            '/1x' => file_get_contents(__DIR__.'/../../fixtures/assets/avatar.png'),
            '/2x' => $avatar,
        ], $uploader);
    }

    /**
     * @return Closure restores the proxy settings
     */
    private function clearProxies(): Closure
    {
        $proxies = [];
        $proxyNames = ['HTTP_PROXY', 'http_proxy', 'HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy', 'NO_PROXY', 'no_proxy'];
        $serverProxies = array_intersect_key($_SERVER, array_flip($proxyNames));

        foreach ($proxyNames as $name) {
            $proxies[$name] = getenv($name);
            putenv($name);
            unset($_SERVER[$name]);
        }

        return function () use ($proxies, $serverProxies): void {
            foreach ($proxies as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
                unset($_SERVER[$name]);

                if (array_key_exists($name, $serverProxies)) {
                    $_SERVER[$name] = $serverProxies[$name];
                }
            }
        };
    }

    /**
     * @param array<string, string> $files request path => contents
     */
    private function uploadFromLocalServer(array $files, AvatarUploader $uploader, int $undecodable = 1): void
    {
        if (! extension_loaded('curl') || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Requires cURL, pcntl and posix for a local HTTP server.');
        }

        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($server, false);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);

        if ($pid === 0) {
            while ($connection = @stream_socket_accept($server, 10)) {
                $path = explode(' ', (string) fgets($connection))[1] ?? '';

                while (($line = fgets($connection)) !== false && trim($line) !== '') {
                }

                @fwrite($connection, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n".$files[$path]);
                fclose($connection);
            }

            exit(0);
        }

        $restoreProxies = $this->clearProxies();

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->exactly($undecodable))
                ->method('warning')
                ->with($this->stringContains('could not be decoded'));

            $container = new Container();
            $container->instance(LoggerInterface::class, $logger);
            $api = $this->createStub(JsonApi::class);
            $api->method('getContainer')->willReturn($container);

            $validator = $this->getStubBuilder(AvatarValidator::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getMaxResolution'])
                ->getStub();
            $validator->method('getMaxResolution')->willReturn(1_000_000);

            $resource = (new ReflectionClass(PinnedAvatarResource::class))->newInstanceWithoutConstructor();

            foreach ([
                'api' => $api,
                'imageValidator' => $validator,
                'imageManager' => new ImageManager(GdDriver::class),
                'avatarUploader' => $uploader,
            ] as $property => $value) {
                (new ReflectionProperty(UserResource::class, $property))->setValue($resource, $value);
            }

            $url = 'http://avatar-fetch.invalid:'.substr($address, strrpos($address, ':') + 1);

            (new ReflectionMethod(UserResource::class, 'uploadAvatarFromUrl'))
                ->invoke($resource, new User(), "$url/1x", isset($files['/2x']) ? "$url/2x" : null);
        } finally {
            $restoreProxies();
            fclose($server);
            posix_kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
        }
    }
}

class CurlUnavailableAvatarResource extends UserResource
{
    protected function canPinConnections(): bool
    {
        return false;
    }
}

class PinnedAvatarResource extends UserResource
{
    public ?string $resolvedIp = '127.0.0.1';

    protected function resolveToAllowedIp(string $host): ?string
    {
        return $this->resolvedIp;
    }
}
