<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\tags;

use Flarum\Group\Group;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The API sets a tag's parent only when the tag is created. Moving it later
 * also needs positions recalculated, which the tag order does.
 */
class ParentTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'position' => 0, 'is_primary' => true, 'parent_id' => null],
                ['id' => 2, 'name' => 'Support', 'slug' => 'support', 'position' => 1, 'is_primary' => true, 'parent_id' => null, 'is_restricted' => true],
                ['id' => 3, 'name' => 'Billing', 'slug' => 'billing', 'position' => 0, 'is_primary' => true, 'parent_id' => 2, 'is_restricted' => true],
                ['id' => 4, 'name' => 'Misc', 'slug' => 'misc', 'position' => null, 'is_primary' => false, 'parent_id' => null, 'is_restricted' => true],
            ],
            User::class => [
                $this->normalUser(),
            ],
            'group_user' => [
                ['user_id' => 2, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'tag2.viewForum'],
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'tag2.edit'],
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'tag3.viewForum'],
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'tag3.edit'],
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'tag4.viewForum'],
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'tag4.edit'],
            ],
        ]);
    }

    protected function create(string $slug, array $attributes, ?string $parentId, array $topLevel = [])
    {
        return $this->send(
            $this->request('POST', '/api/tags', [
                'authenticatedAs' => 1,
                'json' => $topLevel + [
                    'data' => [
                        'type' => 'tags',
                        'attributes' => ['name' => ucfirst($slug), 'slug' => $slug] + $attributes,
                        'relationships' => ['parent' => ['data' => $parentId === null ? null : ['type' => 'tags', 'id' => $parentId]]],
                    ],
                ],
            ])
        );
    }

    protected function update(int $actorId, int $id, ?string $parentId, array $attributes = [], array $topLevel = [])
    {
        $data = [
            'type' => 'tags',
            'id' => (string) $id,
            'relationships' => ['parent' => ['data' => $parentId === null ? null : ['type' => 'tags', 'id' => $parentId]]],
        ];

        if ($attributes !== []) {
            $data['attributes'] = $attributes;
        }

        return $this->send(
            $this->request('PATCH', "/api/tags/$id", [
                'authenticatedAs' => $actorId,
                'json' => $topLevel + ['data' => $data],
            ])
        );
    }

    #[Test]
    public function a_primary_tag_can_be_created_as_a_child()
    {
        $response = $this->create('refunds', ['isPrimary' => true], '2');

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $tag = Tag::where('slug', 'refunds')->firstOrFail();

        $this->assertEquals(2, $tag->parent_id);
        $this->assertTrue($tag->is_primary);
        $this->assertEquals(1, $tag->position);
    }

    #[Test]
    public function a_primary_tag_can_be_created_without_a_parent()
    {
        $response = $this->create('refunds', ['isPrimary' => true], null);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $tag = Tag::where('slug', 'refunds')->firstOrFail();

        $this->assertNull($tag->parent_id);
        $this->assertEquals(2, $tag->position);
    }

    public static function createsWhereTheParentIsNotWritable(): array
    {
        return [
            'secondary tag' => [['isPrimary' => false], []],
            'no flag' => [[], []],
            'flag that is not boolean true' => [['isPrimary' => 1], []],
            'flag in a top-level attributes key' => [['isPrimary' => false], ['attributes' => ['isPrimary' => true]]],
            'flag in a top-level dotted key' => [['isPrimary' => false], ['data.attributes.isPrimary' => true]],
        ];
    }

    #[Test]
    #[DataProvider('createsWhereTheParentIsNotWritable')]
    public function the_parent_is_only_writable_when_creating_a_primary_tag(array $attributes, array $topLevel)
    {
        $response = $this->create('refunds', $attributes, '2', $topLevel);

        $this->assertParentNotWritable($response);
        $this->assertNull(Tag::where('slug', 'refunds')->first());
    }

    public static function parentsThatAreNotTopLevelPrimaryTags(): array
    {
        return [
            'a child tag' => ['3'],
            'a secondary tag' => ['4'],
        ];
    }

    #[Test]
    #[DataProvider('parentsThatAreNotTopLevelPrimaryTags')]
    public function the_parent_must_be_a_top_level_primary_tag(string $parentId)
    {
        $response = $this->create('refunds', ['isPrimary' => true], $parentId);

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('/data/relationships/parent', json_decode($response->getBody(), true)['errors'][0]['source']['pointer']);
        $this->assertNull(Tag::where('slug', 'refunds')->first());
    }

    public static function updates(): array
    {
        return [
            'admin' => [1, []],
            'admin, flag outside the data' => [1, ['attributes' => ['isPrimary' => true]]],
            'tag editor' => [2, []],
            'tag editor, flag outside the data' => [2, ['attributes' => ['isPrimary' => true]]],
            'tag editor, flag in a dotted key' => [2, ['data.attributes.isPrimary' => true]],
        ];
    }

    #[Test]
    #[DataProvider('updates')]
    public function a_child_cannot_be_detached_by_update(int $actorId, array $topLevel)
    {
        $response = $this->update($actorId, 3, null, ['isPrimary' => true], $topLevel);

        $this->assertParentNotWritable($response);
        $this->assertEquals(2, Tag::find(3)->parent_id);
    }

    #[Test]
    #[DataProvider('updates')]
    public function a_tag_cannot_be_given_a_parent_by_update(int $actorId, array $topLevel)
    {
        $response = $this->update($actorId, 4, '2', [], $topLevel);

        $this->assertParentNotWritable($response);
        $this->assertNull(Tag::find(4)->parent_id);
    }

    protected function assertParentNotWritable($response): void
    {
        $body = (string) $response->getBody();

        $this->assertEquals(403, $response->getStatusCode(), $body);
        $this->assertEquals('/data/relationships/parent', json_decode($body, true)['errors'][0]['source']['pointer'], $body);
    }
}
