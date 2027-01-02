<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mcp\Tests\integration\tools;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Mcp\Testing\McpTestCase;
use Flarum\Post\Post;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class DescribeApiTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
        ]);
    }

    #[Test]
    public function field_descriptions_are_surfaced(): void
    {
        $auth = $this->bearer($this->developerToken(2));

        $discussions = $this->toolOutput($this->callTool('describe_api', ['type' => 'discussions'], $auth));
        $attributes = array_column($discussions['attributes'], null, 'name');
        $relationships = array_column($discussions['relationships'], null, 'name');

        // Core's own fields.
        $this->assertSame('Number of visible comment posts, including the first post.', $attributes['commentCount']['description']);
        $this->assertSame('The user who started the discussion.', $relationships['user']['description']);
        $this->assertArrayNotHasKey('description', $attributes['title']);

        // Core's type descriptions live in flarum/mcp's extend.php, keyed by the real type.
        $types = array_column($this->toolOutput($this->callTool('describe_api', [], $auth))['types'], null, 'type');
        $this->assertStringStartsWith('The forum itself', $types['forums']['description']);

        // A field an extension adds, and the type description it gives through Extend\Mcp.
        $this->assertStringStartsWith('The discussion\'s tags.', $relationships['tags']['description']);
        $this->assertStringStartsWith('Tags that discussions are filed under.', $this->toolOutput($this->callTool('describe_api', ['type' => 'tags'], $auth))['description']);
    }

    #[Test]
    public function fields_the_actor_cannot_see_are_not_listed(): void
    {
        $admin = $this->bearer($this->developerToken(1));
        $member = $this->bearer($this->developerToken(2));

        $attributes = fn (array $auth, string $type): array => array_column(
            $this->toolOutput($this->callTool('describe_api', ['type' => $type], $auth))['attributes'],
            'name'
        );

        // Visible to admins only: decided by the actor alone.
        $this->assertContains('version', $attributes($admin, 'forums'));
        $this->assertContains('adminUrl', $attributes($admin, 'forums'));
        $this->assertNotContains('version', $attributes($member, 'forums'));
        $this->assertNotContains('adminUrl', $attributes($member, 'forums'));
        $this->assertContains('title', $attributes($member, 'forums'));

        // editCredentials decides email for admins; for a member it hangs on the user, so it is left out.
        $this->assertContains('email', $attributes($admin, 'users'));
        $this->assertNotContains('email', $attributes($member, 'users'));
        $this->assertContains('username', $attributes($member, 'users'));

        // Never visible to anyone.
        $this->assertNotContains('password', $attributes($admin, 'users'));

        // The summary lists the same fields.
        $summaries = array_column($this->toolOutput($this->callTool('describe_api', [], $member))['types'], null, 'type');
        $this->assertNotContains('version', $summaries['forums']['attributes']);
        $this->assertNotContains('email', $summaries['users']['attributes']);
    }

    #[Test]
    public function operations_the_actor_is_refused_are_not_listed(): void
    {
        $operations = fn (int $userId): array => array_column(
            $this->toolOutput($this->callTool('describe_api', [], $this->bearer($this->developerToken($userId))))['types'],
            'operations',
            'type'
        );

        $this->database()->table('group_permission')
            ->where('permission', 'startDiscussion')
            ->where('group_id', Group::MEMBER_ID)
            ->delete();

        // can('startDiscussion') is decided without a model.
        $this->assertContains('create', $operations(1)['discussions']);
        $this->assertNotContains('create', $operations(2)['discussions']);

        // can('delete') needs the discussion: left to the call.
        $this->assertContains('delete', $operations(2)['discussions']);
    }

    #[Test]
    public function a_field_whose_gate_needs_the_model_is_not_described_as_unwritable(): void
    {
        $this->prepareDatabase([
            Discussion::class => [['id' => 1, 'title' => 'Mine', 'user_id' => 2, 'first_post_id' => 1, 'last_post_number' => 1, 'comment_count' => 1, 'participant_count' => 1, 'created_at' => Carbon::now()->subMinute(), 'last_posted_at' => Carbon::now()->subMinute()]],
            Post::class => [['id' => 1, 'number' => 1, 'discussion_id' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Mine</p></t>', 'created_at' => Carbon::now()->subMinute()]],
        ]);

        $writable = fn (int $userId, string $type, string $kind = 'attributes'): array => array_column(
            $this->toolOutput($this->callTool('describe_api', ['type' => $type], $this->bearer($this->developerToken($userId))))[$kind],
            'writable',
            'name'
        );

        // The author may rename and edit their own, which a blank model can't show.
        $this->assertSame(['create' => true, 'update' => 'depends'], $writable(2, 'discussions')['title']);
        $this->assertSame(['create' => true, 'update' => 'depends'], $writable(2, 'posts')['content']);

        // Decided without the discussion, so still a plain answer.
        $this->assertSame(['create' => true, 'update' => true], $writable(1, 'discussions')['title']);

        // Only comments have editable content, whoever asks.
        $this->assertSame(['create' => true, 'update' => 'depends'], $writable(1, 'posts')['content']);

        // writableOnCreate() never allows an update.
        $this->assertSame(['create' => true, 'update' => false], $writable(2, 'posts', 'relationships')['discussion']);

        $auth = $this->bearer($this->developerToken(2));
        // The post first: renaming adds an event post, which flood control counts.
        $this->toolOutput($this->callTool('update_resource', ['type' => 'posts', 'id' => '1', 'attributes' => ['content' => 'Edited']], $auth));
        $this->toolOutput($this->callTool('update_resource', ['type' => 'discussions', 'id' => '1', 'attributes' => ['title' => 'Renamed']], $auth));

        $this->assertSame('Renamed', Discussion::query()->findOrFail(1)->title);
        $this->assertSame('Edited', Post::query()->findOrFail(1)->content);
    }

    #[Test]
    public function a_gate_that_does_not_type_its_model_is_described_the_same(): void
    {
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->fields(fn (): array => [
                    Schema\Str::make('untyped')->writable(fn ($model, Context $context): bool => $context->getActor()->can('rename', $model)),
                    Schema\Str::make('adminOnly')->writable(fn ($model, Context $context): bool => $context->getActor()->isAdmin()),
                ])
        );

        $discussions = $this->toolOutput($this->callTool('describe_api', ['type' => 'discussions'], $this->bearer($this->developerToken(2))));
        $writable = array_column($discussions['attributes'], 'writable', 'name');

        $this->assertSame('depends', $writable['untyped']['update']);
        $this->assertFalse($writable['adminOnly']['update']);
    }

    #[Test]
    public function guests_are_not_offered_authenticated_operations(): void
    {
        $this->prepareDatabase([
            'group_permission' => [['group_id' => Group::GUEST_ID, 'permission' => 'mcp.use']],
        ]);

        $types = array_column($this->toolOutput($this->callTool('describe_api'))['types'], 'operations', 'type');

        $this->assertEqualsCanonicalizing(['index', 'show'], $types['discussions']);
        $this->assertArrayNotHasKey('notifications', $types);
    }
}
