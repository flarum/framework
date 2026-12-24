<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Nicknames\Tests\integration;

use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * The nickname field appears in the core users descriptor.
 */
class UsersSchemaTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-nicknames');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function fields(int $actorId): array
    {
        $response = $this->send(
            $this->request('GET', '/api/resource-schemas/users', ['authenticatedAs' => $actorId])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        return array_column(json_decode($body, true)['data']['attributes']['fields'], null, 'name');
    }

    #[Test]
    public function nickname_is_described_as_write_only_for_admin()
    {
        $fields = $this->fields(1);

        $this->assertArrayHasKey('nickname', $fields);
        $this->assertSame('string', $fields['nickname']['kind']);
        // `->visible(false)`: the value is serialized as `displayName`, never as `nickname`.
        $this->assertFalse($fields['nickname']['visible']);
        $this->assertSame(['create' => true, 'update' => true], $fields['nickname']['writable']);
        $this->assertTrue($fields['nickname']['nullable']);
    }

    #[Test]
    public function nickname_is_absent_for_a_member_without_edit_nickname_on_others()
    {
        // `editNickname` on another (or a new) user needs `edit`; a member's
        // `user.editOwnNickname` only covers their own row, and the synthetic
        // model is never the actor.
        $fields = $this->fields(2);

        $this->assertArrayNotHasKey('nickname', $fields);
    }

    #[Test]
    public function the_configured_rules_are_left_to_the_server_and_sent_to_nobody()
    {
        $this->setting('flarum-nicknames.regex', '^CONFIGURED_REGEX[a-z]+$');
        $this->setting('flarum-nicknames.min', 5);
        $this->setting('flarum-nicknames.max', 40);

        $fields = $this->fields(1);

        // The nickname's deserializer changes the value before the rules see it.
        $this->assertTrue($fields['nickname']['requiredConditional']);
        $this->assertArrayNotHasKey('constraints', $fields['nickname']);
        $this->assertArrayNotHasKey('constraintsOnUpdate', $fields['nickname']);

        $this->assertStringNotContainsString('CONFIGURED_REGEX', json_encode($fields));
        $this->assertStringNotContainsString('CONFIGURED_REGEX', json_encode($this->fields(2)));
    }

    #[Test]
    public function the_random_username_default_is_not_described_and_writes_nothing()
    {
        $this->setting('flarum-nicknames.random_username', true);

        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        $fields = $this->fields(2);

        $prefix = preg_quote($db->getTablePrefix(), '/');
        $writes = array_filter(
            array_column($db->getQueryLog(), 'query'),
            // The per-request token activity update and "last seen" bump are not the describer's.
            fn (string $sql) => preg_match('/^\s*(insert|update|delete)\b/i', $sql)
                && ! preg_match('/^\s*update\s+[`"]?'.$prefix.'(access_tokens[`"]?\s+set\s+[`"]?last_ip_address|users[`"]?\s+set\s+[`"]?last_seen_at)\b/i', $sql)
        );

        $this->assertSame([], array_values($writes));

        // A closure default is computed server-side on save, never published.
        $this->assertArrayHasKey('username', $fields);
        $this->assertArrayNotHasKey('default', $fields['username']);
    }

    #[Test]
    public function random_usernames_make_username_optional_on_create()
    {
        $this->setting('flarum-nicknames.random_username', true);

        $username = $this->fields(1)['username'];

        $this->assertArrayNotHasKey('required', $username);
        $this->assertArrayNotHasKey('create', $username['requiredWhen'] ?? []);
        $this->assertArrayNotHasKey('requiredConditional', $username);
    }

    #[Test]
    public function random_usernames_leave_a_requirement_on_update_in_place()
    {
        $this->setting('flarum-nicknames.random_username', true);
        $this->extend(
            (new Extend\ApiResource(UserResource::class))
                ->field('username', fn (Schema\Str $field) => $field->requiredOnUpdate())
        );

        $this->assertSame(['update' => true], $this->fields(1)['username']['required'] ?? null);
    }

    #[Test]
    public function without_random_usernames_username_is_required_unless_a_token_is_sent()
    {
        $this->assertSame(
            [['rule' => 'without', 'fields' => ['token']]],
            $this->fields(1)['username']['requiredWhen']['create']
        );
    }
}
