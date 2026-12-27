<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Install;

use Flarum\Foundation\ErrorHandling\ViewFormatter;
use Flarum\Foundation\ErrorHandling\WhoopsFormatter;
use Flarum\Foundation\Paths;
use Flarum\Foundation\UninstalledSite;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Laminas\Diactoros\ServerRequest;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class InstallerErrorTest extends TestCase
{
    private string $directory;
    private Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->directory = sys_get_temp_dir().'/flarum-installer-'.bin2hex(random_bytes(8));
        mkdir($this->directory.'/storage/sessions', recursive: true);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        (new Filesystem())->deleteDirectory($this->directory);

        parent::tearDown();
    }

    private function send(string $method, array $body = []): ResponseInterface
    {
        $site = new UninstalledSite(new Paths([
            'base' => $this->directory,
            'public' => $this->directory.'/public',
            'storage' => $this->directory.'/storage',
        ]), 'http://localhost');

        $app = $site->bootApp();

        // Whoops only shows its HTML page, with the server's variables, on a web server.
        $app->getContainer()->bind(WhoopsFormatter::class, fn (): WhoopsFormatter => new WhoopsFormatter(m::mock(ViewFormatter::class), 'fpm-fcgi'));

        return $app->getRequestHandler()->handle(
            (new ServerRequest([], [], 'http://localhost/', $method))->withHeader('Accept', 'text/html')->withParsedBody($body)
        );
    }

    #[Test]
    public function a_failing_installation_shows_the_exception_as_plain_text(): void
    {
        $response = $this->send('POST');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringStartsWith('text/plain', $response->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith('TypeError: ', (string) $response->getBody());
    }

    #[Test]
    #[DataProvider('rejectedInput')]
    public function errors_the_installer_expects_are_plain_text(array $input, string $message): void
    {
        $response = $this->send('POST', $input + [
            'forumTitle' => 'Test',
            'dbDriver' => 'mariadb',
            'dbHost' => '127.0.0.1:1',
            'dbName' => 'flarum',
            'dbUsername' => 'flarum',
            'dbPassword' => 'password',
            'adminUsername' => 'admin',
            'adminEmail' => 'admin@machine.local',
            'adminPassword' => 'password',
            'adminPasswordConfirmation' => 'password',
        ]);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString($message, (string) $response->getBody());
        $this->assertStringStartsWith('text/plain', $response->getHeaderLine('Content-Type'));
    }

    public static function rejectedInput(): array
    {
        return [
            'invalid input' => [['adminPasswordConfirmation' => 'other'], 'did not match'],
            'a failing step' => [[], 'SQLSTATE'],
        ];
    }

    #[Test]
    public function an_unsupported_method_is_answered_without_the_forums_views(): void
    {
        $this->assertSame(405, $this->send('PUT')->getStatusCode());
    }
}
