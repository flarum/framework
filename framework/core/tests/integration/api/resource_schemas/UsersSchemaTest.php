<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__.'/PinsDescriptorFixture.php';

class UsersSchemaTest extends TestCase
{
    use PinsDescriptorFixture;
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    #[Test]
    public function descriptor_matches_the_js_fixture()
    {
        $this->assertDescriptorFixture('users');
    }

    #[Test]
    public function a_member_gets_only_what_members_may_see_and_do()
    {
        $descriptor = $this->describe('users', 2);
        $fields = $descriptor['fields'];

        // By default sign-up is open and members hold `searchUsers`.
        $this->assertSame(['list' => true, 'create' => true], $descriptor['capabilities']);
        $this->assertSame(['username', 'commentCount', 'discussionCount', 'joinedAt'], $descriptor['sorts']);
        $this->assertSame(['group', 'joinedAt'], array_column($descriptor['filters'], 'key'));

        $this->assertArrayHasKey('displayName', $fields);

        foreach (['isEmailConfirmed', 'emailBouncedAt', 'emailBounceReason'] as $name) {
            $this->assertArrayNotHasKey($name, $fields);
        }

        $this->assertFalse($fields['email']['visible']);
        $this->assertSame(['create' => true], $fields['email']['writable']);
        $this->assertSame(['create' => true], $fields['username']['writable']);
        $this->assertArrayNotHasKey('writable', $fields['groups']);
    }

    #[Test]
    public function the_delete_permission_gives_the_delete_capability()
    {
        $this->prepareDatabase([
            'group_permission' => [
                ['permission' => 'user.delete', 'group_id' => Group::MEMBER_ID],
            ],
        ]);

        $this->assertTrue($this->describe('users', 2)['capabilities']['delete'] ?? false);
    }
}
