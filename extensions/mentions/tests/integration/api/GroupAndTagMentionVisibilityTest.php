<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Group\Permission;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class GroupAndTagMentionVisibilityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-mentions');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'staff', 'email' => 'staff@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Ninja', 'name_plural' => 'Ninjas', 'color' => '#123456', 'icon' => 'fas fa-user-ninja', 'is_hidden' => true],
                ['id' => 11, 'name_singular' => 'Helper', 'name_plural' => 'Helpers', 'color' => '#654321', 'icon' => 'fas fa-life-ring', 'is_hidden' => false],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 11],
            ],
            'group_permission' => [
                ['group_id' => 11, 'permission' => 'viewHiddenGroups'],
                ['group_id' => 11, 'permission' => 'tag4.viewForum'],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'is_restricted' => false, 'last_posted_discussion_id' => 2],
                ['id' => 4, 'name' => 'Staff Room', 'slug' => 'staff-room', 'color' => '#abcdef', 'icon' => 'fas fa-mug-hot', 'is_restricted' => true],
                ['id' => 5, 'name' => 'Rota', 'slug' => 'rota', 'parent_id' => 4, 'is_restricted' => false],
            ],
            Discussion::class => [
                ['id' => 2, 'title' => 'Public discussion', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 100, 'last_post_id' => 101, 'last_post_number' => 2, 'comment_count' => 2],
                ['id' => 3, 'title' => 'Other discussion', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 110, 'last_post_id' => 110, 'last_post_number' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 100, 'number' => 1, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t>first</t>'],
                ['id' => 110, 'number' => 1, 'discussion_id' => 3, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t>other</t>'],
                ['id' => 101, 'number' => 2, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<r><POSTMENTION displayname="admin" id="100" number="1" discussionid="2">@"admin"#p100</POSTMENTION> <GROUPMENTION groupname="Ninjas" id="10">@"Ninjas"#g10</GROUPMENTION> <GROUPMENTION groupname="Helpers" id="11">@"Helpers"#g11</GROUPMENTION> <TAGMENTION id="1" slug="general" tagname="General">#general</TAGMENTION> <TAGMENTION id="4" slug="staff-room" tagname="Staff Room">#staff-room</TAGMENTION> <TAGMENTION id="5" slug="rota" tagname="Rota">#rota</TAGMENTION> <TAGMENTION id="99" slug="gone" tagname="Gone">#gone</TAGMENTION></r>'],
            ],
            'discussion_tag' => [
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 3, 'tag_id' => 1],
            ],
            'post_mentions_post' => [
                ['post_id' => 101, 'mentions_post_id' => 100],
            ],
            'post_mentions_group' => [
                ['post_id' => 101, 'mentions_group_id' => 10],
                ['post_id' => 101, 'mentions_group_id' => 11],
            ],
            'post_mentions_tag' => [
                ['post_id' => 101, 'mentions_tag_id' => 1],
                ['post_id' => 101, 'mentions_tag_id' => 4],
                ['post_id' => 101, 'mentions_tag_id' => 5],
            ],
        ]);
    }

    #[Test]
    public function the_mentioning_posts_discussion_omits_tags_hidden_from_the_reader(): void
    {
        $this->extend(
            (new Extend\ModelVisibility(Tag::class))
                ->scope(function (User $actor, Builder $query): void {
                    $query->where('tags.id', '!=', 1);
                })
        );

        $response = $this->send(
            $this->request('GET', '/api/discussions/2')
                ->withQueryParams(['include' => 'firstPost.mentionedBy.discussion.tags'])
        );

        $this->assertSame(200, $response->getStatusCode());
        $document = json_decode((string) $response->getBody(), true);
        $included = collect($document['included']);
        $this->assertSame('2', $included->where('type', 'posts')->firstWhere('id', '101')['relationships']['discussion']['data']['id']);
        $this->assertSame([], $document['data']['relationships']['tags']['data']);
        $this->assertTrue($included->where('type', 'tags')->isEmpty());
    }

    public static function endpointsRenderingTheMentioningPost(): array
    {
        return [
            'show post' => ['/api/posts/101', []],
            'list posts' => ['/api/posts', ['filter' => ['discussion' => 2]]],
            'show discussion' => ['/api/discussions/2', []],
            'list discussions' => ['/api/discussions', ['include' => 'lastPost']],
            'mentioned by' => ['/api/posts/100', ['include' => 'mentionedBy']],
            'nested include' => ['/api/discussions', ['include' => 'lastPost,tags.lastPostedDiscussion.lastPost', 'filter' => ['author' => 'normal']]],
        ];
    }

    #[Test]
    #[DataProvider('endpointsRenderingTheMentioningPost')]
    public function mentions_of_groups_and_tags_the_actor_cannot_see_do_not_describe_them(string $path, array $query)
    {
        foreach ([null, 2] as $actorId) {
            $this->assertHiddenMentionsAreNotDescribed($this->contentHtmlOfPost101($path, $query, $actorId));
        }
    }

    #[Test]
    #[DataProvider('endpointsRenderingTheMentioningPost')]
    public function mentions_of_groups_and_tags_the_actor_can_see_describe_them(string $path, array $query)
    {
        foreach ([1, 3] as $actorId) {
            $html = $this->contentHtmlOfPost101($path, $query, $actorId);

            $this->assertStringContainsString('@Ninjas', $html);
            $this->assertStringContainsString('#123456', $html);
            $this->assertStringContainsString('Staff Room', $html);
            $this->assertStringContainsString('/t/staff-room', $html);
            $this->assertStringContainsString('/t/rota', $html);
            $this->assertStringNotContainsString('[not available]', $html);
            $this->assertStringContainsString('Gone', $html);
        }
    }

    #[Test]
    public function viewers_with_different_permissions_do_not_share_results()
    {
        foreach ([3, 2, 3] as $actorId) {
            $html = $this->contentHtmlOfPost101('/api/posts/101', [], $actorId);

            $this->assertSame($actorId === 3, str_contains($html, '@Ninjas'));
            $this->assertSame($actorId === 3, str_contains($html, 'Staff Room'));
        }
    }

    public static function rendersWithoutAViewer(): array
    {
        return [
            'no request' => [null],
            'a request without an actor' => [new ServerRequest([], [], '/', 'GET')],
        ];
    }

    #[Test]
    #[DataProvider('rendersWithoutAViewer')]
    public function renders_without_a_viewer_only_describe_groups_and_tags_guests_can_see(?ServerRequestInterface $request)
    {
        $this->app();

        $this->assertHiddenMentionsAreNotDescribed(CommentPost::query()->findOrFail(101)->formatContent($request));
    }

    /**
     * They may go to people who can see the forum, even when guests cannot.
     */
    #[Test]
    public function renders_without_a_viewer_describe_unrestricted_tags_when_guests_cannot_view_the_forum()
    {
        $this->app();

        Permission::query()->where('permission', 'viewForum')->delete();

        $this->assertHiddenMentionsAreNotDescribed(CommentPost::query()->findOrFail(101)->formatContent());
    }

    #[Test]
    public function hidden_groups_and_tags_are_looked_up_once_for_all_posts()
    {
        $this->app();

        $this->copyPost101();

        $queries = $this->queriesDuring(fn (): string => $this->contentHtmlOfPost101('/api/posts', ['filter' => ['discussion' => 2]], 2));

        foreach (['groups', 'tags'] as $table) {
            $lookups = $this->visibilityLookups($queries, $table);

            $this->assertCount(1, $lookups, implode("\n", $lookups));
        }
    }

    #[Test]
    public function hidden_groups_and_tags_are_looked_up_once_for_renders_without_a_viewer()
    {
        $this->app();

        $this->copyPost101();

        $queries = $this->queriesDuring(function (): void {
            foreach (CommentPost::query()->where('discussion_id', 2)->where('number', '>', 1)->get() as $post) {
                $this->assertHiddenMentionsAreNotDescribed($post->formatContent());
            }
        });

        foreach (['groups', 'tags'] as $table) {
            $lookups = $this->visibilityLookups($queries, $table);

            $this->assertCount(1, $lookups, implode("\n", $lookups));
        }
    }

    /**
     * A queue worker renders for many jobs, and what guests can see may change between them.
     */
    #[Test]
    public function renders_without_a_viewer_in_a_queued_job_do_not_reuse_an_earlier_jobs_lookup()
    {
        $this->app();

        $html = CommentPost::query()->findOrFail(101)->formatContent();

        $this->assertStringContainsString('@Helpers', $html);
        $this->assertStringContainsString('/t/general', $html);

        Group::query()->whereKey(11)->update(['is_hidden' => true]);
        Tag::query()->whereKey(1)->update(['is_restricted' => true]);

        $this->app()->getContainer()->make('events')->dispatch(new JobProcessing('database', $this->createStub(Job::class)));

        $html = CommentPost::query()->findOrFail(101)->formatContent();

        $this->assertStringNotContainsString('@Helpers', $html);
        $this->assertStringNotContainsString('#654321', $html);
        $this->assertStringNotContainsString('/t/general', $html);
    }

    #[Test]
    public function renders_without_a_viewer_follow_changes_to_guest_permissions()
    {
        $this->app();

        $this->database()->table('group_permission')->insert(['group_id' => Group::GUEST_ID, 'permission' => 'tag4.viewForum']);

        $this->assertStringContainsString('Staff Room', CommentPost::query()->findOrFail(101)->formatContent());

        $response = $this->send($this->request('POST', '/api/permission', [
            'authenticatedAs' => 1,
            'json' => ['permission' => 'tag4.viewForum', 'groupIds' => [11]],
        ]));

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());

        $this->assertHiddenMentionsAreNotDescribed(CommentPost::query()->findOrFail(101)->formatContent());
    }

    /**
     * Jobs on the sync queue run inside the request that dispatched them.
     */
    #[Test]
    public function a_sync_job_keeps_the_lookups_of_renders_without_a_viewer()
    {
        $this->app();

        $queries = $this->queriesDuring(function (): void {
            CommentPost::query()->findOrFail(101)->formatContent();

            $this->app()->getContainer()->make('events')->dispatch(new JobProcessing('sync', new SyncJob($this->app()->getContainer(), '{}', 'sync', 'default')));

            CommentPost::query()->findOrFail(101)->formatContent();
        });

        foreach (['groups', 'tags'] as $table) {
            $lookups = $this->visibilityLookups($queries, $table);

            $this->assertCount(1, $lookups, implode("\n", $lookups));
        }
    }

    private function copyPost101(): void
    {
        $content = Post::query()->whereKey(101)->value('content');

        foreach (range(3, 8) as $number) {
            Post::query()->insert(['id' => 200 + $number, 'number' => $number, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => $content]);
            $this->database()->table('post_mentions_group')->insert(['post_id' => 200 + $number, 'mentions_group_id' => 11]);
        }
    }

    /**
     * @return string[]
     */
    private function queriesDuring(callable $callback): array
    {
        $this->database()->flushQueryLog();
        $this->database()->enableQueryLog();

        $callback();

        $this->database()->disableQueryLog();

        return array_column($this->database()->getQueryLog(), 'query');
    }

    /**
     * @param string[] $queries
     * @return string[]
     */
    private function visibilityLookups(array $queries, string $table): array
    {
        return preg_grep('/^select id from \w*'.$table.' where .*id not in/', str_replace(['"', '`'], '', $queries));
    }

    private function assertHiddenMentionsAreNotDescribed(string $html): void
    {
        foreach (['Ninjas', '#123456', 'fa-user-ninja', 'Staff Room', 'staff-room', '#abcdef', 'fa-mug-hot', 'Rota', 'rota'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }

        $this->assertStringContainsString('@[not available]', $html);
        $this->assertMatchesRegularExpression('/TagMention--deleted" data-id="4">\s*<span class="TagMention-text">\s*\[not available\]/', $html);

        $this->assertStringContainsString('@Helpers', $html);
        $this->assertStringContainsString('/t/general', $html);
        $this->assertStringContainsString('Gone', $html);
    }

    private function contentHtmlOfPost101(string $path, array $query, ?int $actorId): string
    {
        $response = $this->send(
            $this->request('GET', $path, $actorId ? ['authenticatedAs' => $actorId] : [])->withQueryParams($query)
        );

        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $document = json_decode($body, true);
        $resources = array_merge(isset($document['data'][0]) ? $document['data'] : [$document['data']], $document['included'] ?? []);

        foreach ($resources as $resource) {
            if ($resource['type'] === 'posts' && $resource['id'] === '101') {
                return $resource['attributes']['contentHtml'];
            }
        }

        $this->fail("Post 101 is not in the response to $path");
    }
}
