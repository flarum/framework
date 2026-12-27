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

class GroupsSchemaTest extends TestCase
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
            Group::class => array_map(
                fn (int $id) => ['id' => $id, 'name_singular' => "Group $id", 'name_plural' => "Groups $id"],
                range(101, 125)
            ),
        ]);
    }

    /** @return array<int, array<string, mixed>> attributes by group id */
    private function listGroups(int $actorId): array
    {
        $response = $this->send(
            $this->request('GET', '/api/groups', ['authenticatedAs' => $actorId])
        );

        return array_column(json_decode((string) $response->getBody(), true)['data'], 'attributes', 'id');
    }

    #[Test]
    public function descriptor_matches_the_js_fixture()
    {
        $this->assertDescriptorFixture('groups');
    }

    #[Test]
    public function a_member_can_describe_but_not_create_or_write()
    {
        $descriptor = $this->describe('groups', 2);

        $this->assertSame(['list' => true, 'create' => false], $descriptor['capabilities']);

        foreach ($descriptor['fields'] as $name => $field) {
            $this->assertArrayNotHasKey('writable', $field, $name);
            $this->assertArrayNotHasKey('required', $field, $name);
        }
    }

    #[Test]
    public function an_admin_gets_every_group_and_may_delete_all_but_the_built_in_ones()
    {
        $groups = $this->listGroups(1);

        $this->assertCount(29, $groups);
        $this->assertNotContains(false, array_column($groups, 'canEdit'));
        $this->assertEqualsCanonicalizing(
            [Group::ADMINISTRATOR_ID, Group::GUEST_ID, Group::MEMBER_ID],
            array_keys(array_filter($groups, fn (array $group) => ! $group['canDelete']))
        );
    }

    #[Test]
    public function a_member_may_neither_edit_nor_delete_groups()
    {
        $groups = $this->listGroups(2);

        $this->assertCount(29, $groups);
        $this->assertNotContains(true, array_column($groups, 'canEdit'));
        $this->assertNotContains(true, array_column($groups, 'canDelete'));
    }
}
