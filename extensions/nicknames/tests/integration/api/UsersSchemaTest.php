<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Nicknames\Tests\integration;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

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

    private function fields(int $actorId): array
    {
        $response = $this->send(
            $this->request('GET', '/api/resource-schemas/users', ['authenticatedAs' => $actorId])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        return array_column(json_decode($body, true)['data']['attributes']['fields'], null, 'name');
    }

    #[Test]
    public function an_admin_may_write_the_nickname_and_the_server_keeps_its_rules()
    {
        $this->setting('flarum-nicknames.regex', '^CONFIGURED[a-z]+$');

        $nickname = $this->fields(1)['nickname'];

        // Serialized as `displayName` only.
        $this->assertFalse($nickname['visible']);
        $this->assertSame(['create' => true, 'update' => true], $nickname['writable']);
        $this->assertTrue($nickname['requiredConditional']);
        $this->assertStringNotContainsString('CONFIGURED', json_encode($nickname));
    }

    #[Test]
    public function the_nickname_is_not_described_to_a_member_who_may_only_edit_their_own()
    {
        $this->assertArrayNotHasKey('nickname', $this->fields(2));
    }

    #[Test]
    public function random_usernames_make_the_username_optional_on_create()
    {
        $this->setting('flarum-nicknames.random_username', true);

        $username = $this->fields(1)['username'];

        $this->assertArrayNotHasKey('required', $username);
        $this->assertArrayNotHasKey('requiredWhen', $username);
        $this->assertArrayNotHasKey('requiredConditional', $username);
        $this->assertArrayNotHasKey('default', $username);
    }
}
