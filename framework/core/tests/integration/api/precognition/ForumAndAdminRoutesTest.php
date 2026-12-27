<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\precognition;

require_once __DIR__.'/PrecognitionTestHelpers.php';

use Flarum\Extend;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Laminas\Diactoros\Response\EmptyResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ForumAndAdminRoutesTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use PrecognitionTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    protected function registerRequest(): ServerRequestInterface
    {
        return $this->jsonRequest('POST', '/register', [
            'username' => 'newcomer',
            'email' => 'newcomer@machine.local',
            'password' => 'long-enough-password',
        ]);
    }

    protected function assertRefused(ResponseInterface $response): void
    {
        $this->assertEquals(400, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('precognition_not_supported', $this->errorCode($response));
        $this->assertEquals('true', $response->getHeaderLine('Precognition'));
        $this->assertStringContainsString('Precognition', $response->getHeaderLine('Vary'));
    }

    public static function headerValues(): array
    {
        return [
            'true' => ['true'],
            'another value' => ['1'],
            'true, false' => ['true, false'],
        ];
    }

    #[Test]
    #[DataProvider('headerValues')]
    public function registering_is_refused_without_creating_the_account(string $value)
    {
        $response = $this->send($this->registerRequest()->withHeader('Precognition', $value));

        $this->assertEquals(0, User::query()->where('username', 'newcomer')->count());
        $this->assertRefused($response);
    }

    #[Test]
    public function registering_without_the_header_creates_the_account()
    {
        $response = $this->send($this->registerRequest());

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(1, User::query()->where('username', 'newcomer')->count());
    }

    #[Test]
    public function logging_in_is_refused_without_creating_a_session_token()
    {
        $response = $this->send($this->precognitive($this->jsonRequest('POST', '/login', [
            'identification' => 'normal',
            'password' => 'too-obscure',
        ])));

        $this->assertEquals(0, AccessToken::query()->where('user_id', 2)->count());
        $this->assertRefused($response);
    }

    public static function pages(): array
    {
        return [
            'forum' => ['/all'],
            'admin' => ['/admin'],
        ];
    }

    #[Test]
    #[DataProvider('pages')]
    public function pages_are_refused(string $path)
    {
        $this->assertRefused($this->send($this->precognitive($this->jsonRequest('GET', $path, null, 1))));
    }

    public static function frontends(): array
    {
        return [
            'forum' => ['forum', '/probe'],
            'admin' => ['admin', '/admin/probe'],
        ];
    }

    #[Test]
    #[DataProvider('frontends')]
    public function a_route_named_like_an_api_create_endpoint_is_refused_without_running(string $frontend, string $path)
    {
        $this->extend(
            (new Extend\Routes($frontend))->post('/probe', 'users.create', RecordingController::class)
        );

        RecordingController::$ran = false;

        $response = $this->send($this->precognitive($this->jsonRequest('POST', $path, null, 1))->withAttribute('bypassCsrfToken', true));

        $this->assertFalse(RecordingController::$ran);
        $this->assertRefused($response);
    }
}

class RecordingController implements RequestHandlerInterface
{
    public static bool $ran = false;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        self::$ran = true;

        return new EmptyResponse();
    }
}
