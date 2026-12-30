<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\users;

use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\AvatarUploader;
use Flarum\User\Event\RegisteringFromProvider;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Events\QueryExecuted;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class ConcurrentUniqueValuesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private bool $raced = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    /**
     * Store another user with the value once validation has found it free.
     */
    private function raceFor(string $field, string $value): void
    {
        $this->app();

        $this->database()->listen(function (QueryExecuted $query) use ($field, $value): void {
            if (! $this->raced && str_starts_with($query->sql, 'select count(*)') && in_array($value, $query->bindings, true)) {
                $this->raced = true;
                $query->connection->table('users')->insert([$field => $value] + [
                    'username' => 'first',
                    'email' => 'first@machine.local',
                    'password' => '',
                ]);
            }
        });
    }

    private function assertTaken(string $field, ResponseInterface $response): void
    {
        $body = (string) $response->getBody();

        $this->assertTrue($this->raced);
        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertEquals([[
            'status' => '422',
            'code' => 'validation_error',
            'source' => ['pointer' => "/data/attributes/$field"],
            'detail' => "The $field has already been taken.",
        ]], json_decode($body, true)['errors']);
    }

    private function create(array $attributes): ResponseInterface
    {
        return $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => ['type' => 'users', 'attributes' => $attributes]],
            ])->withAttribute('bypassCsrfToken', true)
        );
    }

    private function update(array $attributes): ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', '/api/users/2', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'users', 'id' => '2', 'attributes' => $attributes]],
            ])
        );
    }

    public static function takenValueProvider(): array
    {
        return [
            'username' => ['username', 'raced'],
            'email' => ['email', 'raced@machine.local'],
        ];
    }

    #[Test]
    #[DataProvider('takenValueProvider')]
    public function a_value_taken_during_sign_up_is_a_validation_error(string $field, string $value)
    {
        $this->raceFor($field, $value);

        $response = $this->create([$field => $value] + [
            'username' => 'second',
            'email' => 'second@machine.local',
            'password' => 'too-obscure',
        ]);

        $this->assertTaken($field, $response);
        $this->assertEquals(1, User::where($field, $value)->count());
    }

    #[Test]
    #[DataProvider('takenValueProvider')]
    public function a_value_taken_during_an_update_is_a_validation_error(string $field, string $value)
    {
        $this->raceFor($field, $value);

        $this->assertTaken($field, $this->update([$field => $value]));
        $this->assertEquals($this->normalUser()[$field], User::findOrFail(2)->$field);
    }

    #[Test]
    public function a_provided_username_taken_during_sign_up_is_a_validation_error_and_leaves_no_avatar()
    {
        $path = null;

        $this->extend(
            (new Extend\Event)->listen(RegisteringFromProvider::class, function (RegisteringFromProvider $event) use (&$path): void {
                $container = $this->app()->getContainer();
                $image = $container->make(ImageManager::class)->create(300, 300);

                $container->make(AvatarUploader::class)->upload($event->user, $image);
                $path = $event->user->getAttributes()['avatar_url'];

                $this->assertTrue($container->make(Factory::class)->disk('flarum-avatars')->exists($path));
            })
        );

        $this->raceFor('username', 'raced');

        $token = RegistrationToken::generate('flarum', '1', ['username' => 'raced', 'email' => 'second@machine.local'], []);
        $token->saveOrFail();

        $this->assertTaken('username', $this->create(['token' => $token->token]));
        $this->assertNotNull($path);

        $disk = $this->app()->getContainer()->make(Factory::class)->disk('flarum-avatars');

        foreach (['', '@2x', '@3x'] as $suffix) {
            $this->assertFalse($disk->exists(str_replace('.webp', "$suffix.webp", $path)));
        }

        $this->assertTrue(RegistrationToken::query()->whereKey($token->token)->exists());
    }

    #[Test]
    public function a_duplicate_in_another_table_is_still_a_database_error()
    {
        $this->raceFor('username', 'renamed');
        $connection = $this->database();
        $refused = false;

        $connection->beforeExecuting(function (string $sql) use ($connection, &$refused): void {
            if ($this->raced && preg_match('/^update ["`]\w*users["`]/i', $sql)) {
                $refused = true;
                $connection->table('groups')->insert(['id' => 1, 'name_singular' => 'a', 'name_plural' => 'b']);
            }
        });

        $response = $this->update(['username' => 'renamed']);

        $this->assertTrue($refused);
        $this->assertEquals(500, $response->getStatusCode());
        $this->assertEquals('db_error', json_decode((string) $response->getBody(), true)['errors'][0]['code']);
    }
}
