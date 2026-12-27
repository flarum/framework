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
use Flarum\Foundation\Config;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Server\RequestHandlerInterface;

class RefusalTest extends TestCase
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

    public static function headerValues(): array
    {
        return [
            'sent twice' => ['true, TRUE', 204],
            'not true' => ['1', 400],
            'only partly true' => ['true, false', 400],
        ];
    }

    #[Test]
    #[DataProvider('headerValues')]
    public function no_header_value_lets_the_request_write(string $value, int $status)
    {
        $response = $this->send($this->jsonRequest('POST', '/api/groups', 1, [
            'data' => ['attributes' => ['nameSingular' => 'precog', 'namePlural' => 'precogs']],
        ])->withHeader('Precognition', $value));

        $this->assertEquals($status, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(0, Group::query()->where('name_singular', 'precog')->count());
    }

    #[Test]
    public function api_routes_without_support_are_refused_without_running()
    {
        $delete = $this->send($this->precognitive($this->jsonRequest('DELETE', '/api/groups/4', 1)));
        $settings = $this->send($this->precognitive($this->jsonRequest('POST', '/api/settings', 1, ['forum_title' => 'changed'])));

        $this->assertRefused($delete);
        $this->assertRefused($settings);
        $this->assertNotNull(Group::query()->find(4));
        $this->assertEquals(0, $this->database()->table('settings')->where('value', 'changed')->count());
    }

    #[Test]
    public function a_replaced_api_route_is_refused_without_running()
    {
        $controller = $this->createMock(RequestHandlerInterface::class);
        $controller->expects($this->never())->method('handle');

        $this->extend(
            (new Extend\Routes('api'))
                ->remove('groups.create')
                ->post('/groups', 'groups.create', fn (): RequestHandlerInterface => $controller)
        );

        $this->assertRefused($this->send($this->precognitive($this->jsonRequest('POST', '/api/groups', 1))));
    }

    #[Test]
    public function a_dry_run_still_needs_a_csrf_token()
    {
        $response = $this->send($this->precognitive($this->request('POST', '/api/users')));

        $this->assertEquals('csrf_token_mismatch', json_decode((string) $response->getBody(), true)['errors'][0]['code']);
    }

    #[Test]
    public function registering_and_logging_in_are_refused_without_an_account_or_token()
    {
        $register = $this->send($this->precognitive($this->jsonRequest('POST', '/register', null, [
            'username' => 'newcomer', 'email' => 'newcomer@machine.local', 'password' => 'long-enough-password',
        ])));
        $login = $this->send($this->precognitive($this->jsonRequest('POST', '/login', null, [
            'identification' => 'normal', 'password' => 'too-obscure',
        ])));

        $this->assertRefused($register);
        $this->assertRefused($login);
        $this->assertEquals(0, User::query()->where('username', 'newcomer')->count());
        $this->assertEquals(0, AccessToken::query()->count());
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
    public function a_frontend_route_named_like_an_api_endpoint_is_refused(string $frontend, string $path)
    {
        $this->extend(
            (new Extend\Routes($frontend))->post('/probe', 'users.create', fn (): RequestHandlerInterface => $this->createStub(RequestHandlerInterface::class))
        );

        $this->assertRefused($this->send($this->precognitive($this->jsonRequest('POST', $path, 1))));
    }

    #[Test]
    public function a_pending_update_is_refused_without_migrating()
    {
        $this->setting('version', '0.1.0');

        $config = $this->app()->getContainer()->make(Config::class);

        $response = $this->send($this->precognitive($this->request('POST', '/')->withParsedBody([
            'databaseUsername' => $config['database.username'],
            'databasePassword' => $config['database.password'],
            'databaseName' => $config['database.database'],
        ])));

        $this->assertRefused($response);
        $this->assertEquals('0.1.0', $this->database()->table('settings')->where('key', 'version')->value('value'));
    }
}
