<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

use Flarum\Api\Context;
use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Stringable;
use Tobyz\JsonApiServer\Schema\Field\Field;

class DescriptorPrivacyTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int ADMIN = 1;
    private const int MEMBER = 2;
    private const int MODERATOR = 3;

    protected function setUp(): void
    {
        parent::setUp();

        // The test install runs in debug mode, in which errors carry a stack trace.
        $this->config('debug', false);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'storedusername', 'email' => 'stored-email@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Mod', 'name_plural' => 'Mods', 'is_hidden' => 0],
                ['id' => 11, 'name_singular' => 'HiddenGroup', 'name_plural' => 'HiddenGroups', 'is_hidden' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 10],
                ['user_id' => 5, 'group_id' => 11],
            ],
            'group_permission' => [
                // Without editCredentials and viewLastSeenAt.
                ['permission' => 'user.edit', 'group_id' => 10],
                ['permission' => 'user.editGroups', 'group_id' => 10],
                ['permission' => 'searchUsers', 'group_id' => 10],
            ],
            AccessToken::class => [
                ['id' => 50, 'token' => 'storedtoken0123456789abcdef0123456789ab', 'user_id' => 5, 'type' => 'developer', 'title' => 'StoredTokenTitle', 'last_ip_address' => '10.66.66.66', 'created_at' => '2024-01-01 00:00:00', 'last_activity_at' => '2024-01-01 00:00:00'],
            ],
        ]);
    }

    private function addFields(Field ...$fields): void
    {
        $this->extend((new Extend\ApiResource(UserResource::class))->fields(fn () => $fields));
    }

    private function body(string $type, int $actorId): string
    {
        $response = $this->send($this->request('GET', '/api/resource-schemas/'.$type, ['authenticatedAs' => $actorId]));
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return $body;
    }

    private function describe(string $type, int $actorId): array
    {
        return json_decode($this->body($type, $actorId), true)['data']['attributes'];
    }

    private function fields(int $actorId): array
    {
        return array_column($this->describe('users', $actorId)['fields'], null, 'name');
    }

    #[Test]
    public function no_descriptor_carries_stored_values_or_internals()
    {
        $throws = fn () => throw new RuntimeException('EXCEPTION_MESSAGE');
        $email = fn () => User::query()->orderByDesc('id')->value('email');

        $this->addFields(
            Schema\Str::make('throws')->visible($throws)->writable()->rule($throws)->default($throws),
            Schema\Str::make('default')->writable()->default($email),
            Schema\Str::make('in')->writable()->rule(fn () => Rule::in(Group::query()->pluck('name_singular')->all())),
            Schema\Str::make('notIn')->writable()->rule(fn () => Rule::notIn(User::query()->pluck('email')->all())),
        );

        foreach ([self::ADMIN, self::MEMBER, self::MODERATOR] as $actorId) {
            foreach (['users', 'groups', 'access-tokens'] as $type) {
                $body = $this->body($type, $actorId);

                foreach (['stored', 'HiddenGroup', 'StoredToken', '10.66.66.66', 'EXCEPTION_MESSAGE', 'Exception', 'Flarum\\\\', '.php', 'SQLSTATE'] as $value) {
                    $this->assertStringNotContainsString($value, $body, "actor $actorId, $type");
                }
            }
        }
    }

    #[Test]
    public function a_moderator_gets_exactly_their_permissions()
    {
        // In the same app, so that nothing of the admin's descriptor may be kept.
        $this->assertContains('email', array_column($this->describe('users', self::ADMIN)['filters'], 'key'));

        $descriptor = $this->describe('users', self::MODERATOR);
        $fields = array_column($descriptor['fields'], null, 'name');
        $filters = array_column($descriptor['filters'], 'key');

        $this->assertSame(['update' => true], $fields['groups']['writable']);
        $this->assertFalse($fields['email']['visible']);
        $this->assertArrayNotHasKey('update', $fields['email']['writable']);
        $this->assertArrayNotHasKey('update', $fields['password']['writable']);
        $this->assertArrayNotHasKey('isEmailConfirmed', $fields);
        $this->assertNotContains('email', $filters);
        $this->assertNotContains('lastSeenAt', $filters);
        $this->assertArrayNotHasKey('delete', $descriptor['capabilities']);
    }

    #[Test]
    public function the_sign_up_fields_are_not_described_when_sign_up_is_closed()
    {
        $this->setting('allow_sign_up', false);

        $this->assertSame([], array_intersect(['email', 'password', 'token', 'colorScheme'], array_keys($this->fields(self::MEMBER))));
    }

    #[Test]
    public function describing_runs_no_setter_or_default()
    {
        $ran = [];
        $run = function (string $what) use (&$ran) {
            return function () use (&$ran, $what) {
                $ran[] = $what;
            };
        };

        $this->addFields(Schema\Str::make('probe')->writable()->set($run('set'))->save($run('save'))->default($run('default')));

        $this->assertArrayHasKey('probe', $this->fields(self::ADMIN));
        $this->assertSame([], $ran);
    }

    #[Test]
    public function a_field_whose_closures_throw_fails_closed()
    {
        $throws = fn () => throw new RuntimeException();

        $this->addFields(
            Schema\Str::make('rules')->writable()->rule($throws),
            Schema\Str::make('visibility')->visible($throws),
        );

        $fields = $this->fields(self::MEMBER);

        $this->assertTrue($fields['rules']['requiredConditional']);
        $this->assertArrayNotHasKey('constraints', $fields['rules']);
        $this->assertArrayNotHasKey('visibility', $fields);
    }

    #[Test]
    public function a_static_default_is_published_to_who_can_write_it_on_create()
    {
        $this->addFields(
            Schema\Str::make('static')->writableOnCreate()->default('static-default'),
            Schema\Str::make('closure')->writableOnCreate()->default(fn () => 'closure-default'),
            Schema\Str::make('admin')->writable(fn (User $user, Context $context) => $context->getActor()->isAdmin())->default('admin-default'),
        );

        $fields = $this->fields(self::MEMBER);

        $this->assertSame('static-default', $fields['static']['default']);
        $this->assertArrayNotHasKey('default', $fields['closure']);
        $this->assertArrayNotHasKey('default', $fields['admin']);
        $this->assertSame('admin-default', $this->fields(self::ADMIN)['admin']['default']);
    }

    #[Test]
    public function the_parameters_of_a_closure_built_rule_are_published_nowhere()
    {
        $constraints = [
            'string' => fn () => 'max:7391',
            'regex' => fn () => 'regex:/^closurevalue$/',
            'object' => fn () => Rule::in(['closurevalue']),
            'objectWithSeveralRules' => fn () => Rule::numeric()->between(7391, 7392),
            'arrayForm' => fn () => ['max', 7391],
            'changingObject' => fn () => new class implements Stringable {
                private array $texts = ['max:5', 'in:closurevalue'];

                public function __toString(): string
                {
                    return array_shift($this->texts) ?? 'in:closurevalue';
                }
            },
        ];
        $conditions = [
            'condition' => fn () => 'required_if:closurevalue,7391',
            'conditionObject' => fn () => new Rules\RequiredWith('closurevalue'),
            'conditionArrayForm' => fn () => ['required_if', 'closurevalue', '7391'],
        ];
        $rules = $constraints + $conditions;

        $this->addFields(
            ...array_map(fn (string $name) => Schema\Str::make($name)->rule($rules[$name])->writable(), array_keys($rules)),
            ...[
                Schema\Str::make('withMessage')
                    ->rule(fn () => 'max:7391')
                    ->rule('max:100')
                    ->validationMessages(['withMessage.max' => 'At most :max'])
                    ->writable(),
                Schema\Str::make('literalObject')->rules([Rule::in(['a'])], true, false)->writable(),
            ]
        );

        $body = $this->body('users', self::ADMIN);
        $fields = array_column(json_decode($body, true)['data']['attributes']['fields'], null, 'name');

        $this->assertStringNotContainsString('closurevalue', $body);
        $this->assertStringNotContainsString('739', $body);

        foreach (array_keys($constraints) as $name) {
            $this->assertArrayNotHasKey('constraints', $fields[$name], $name);
        }

        foreach (array_keys($conditions) as $name) {
            $this->assertTrue($fields[$name]['requiredConditional'], $name);
        }

        $this->assertSame(['maxLength' => 100, 'messages' => ['maxLength' => 'At most 100']], $fields['withMessage']['constraints']);
        $this->assertSame(['enum' => ['a']], $fields['literalObject']['constraints']);
    }

    #[Test]
    public function a_closure_built_rule_still_counts_by_its_name()
    {
        $this->addFields(
            Schema\Str::make('numeric')->writable()->rule(fn () => Rule::numeric()->min(5))->rule('max:100'),
            Schema\Str::make('sometimes')->writable()->rule(fn () => 'sometimes')->required(),
            Schema\Str::make('exclude')->writable()->rule(fn () => 'exclude_if:other,1')->required(),
            Schema\Str::make('required')->writable()->rule(fn () => 'required')->rule(fn () => 'nullable'),
        );

        $fields = $this->fields(self::MEMBER);

        $this->assertSame(['maximum' => 100], $fields['numeric']['constraints']);
        $this->assertSame(['filled' => true], $fields['sometimes']['constraints']);
        $this->assertTrue($fields['exclude']['requiredConditional']);
        $this->assertSame(['create' => true, 'update' => true], $fields['required']['required']);
        $this->assertTrue($fields['required']['nullable']);
    }

    #[Test]
    public function a_rule_is_published_only_to_the_actors_it_applies_to()
    {
        $admin = fn (Context $context) => $context->getActor()->isAdmin();

        $this->addFields(
            Schema\Str::make('conditional')->writable()->rule('max:100', $admin)->rule('required_if:username,a', $admin)
        );

        $field = $this->fields(self::ADMIN)['conditional'];

        $this->assertSame(['maxLength' => 100], $field['constraints']);
        $this->assertSame([['rule' => 'if', 'fields' => ['username'], 'values' => ['a']]], $field['requiredWhen']['create']);

        $field = $this->fields(self::MEMBER)['conditional'];

        $this->assertArrayNotHasKey('constraints', $field);
        $this->assertArrayNotHasKey('requiredWhen', $field);
        $this->assertArrayNotHasKey('requiredConditional', $field);
    }
}
