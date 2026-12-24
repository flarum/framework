<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Sticky\tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Sticky\Api\ExcerptMentions;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class StickyExcerptMentionVisibilityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-sticky', 'flarum-mentions');

        $now = Carbon::now();
        $discussion = fn (int $id, array $attributes = []): array => $attributes + ['id' => $id, 'title' => "Discussion $id", 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => 1, 'first_post_id' => $id, 'comment_count' => 1, 'is_sticky' => true, 'last_post_number' => 1];
        $post = fn (int $id, string $content, array $attributes = []): array => $attributes + ['id' => $id, 'discussion_id' => $id, 'created_at' => $now, 'user_id' => 1, 'type' => 'comment', 'number' => 1, 'content' => $content];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Secret', 'name_plural' => 'Secrets', 'is_hidden' => true],
                ['id' => 11, 'name_singular' => 'Helper', 'name_plural' => 'Helpers', 'is_hidden' => false],
            ],
            Discussion::class => [
                $discussion(1),
                $discussion(2),
                $discussion(3, ['is_sticky' => false]),
                $discussion(4, ['is_sticky' => false]),
            ],
            Post::class => [
                $post(1, '<r><p>Ask <GROUPMENTION groupname="Secrets" id="10">@"typed"#g10</GROUPMENTION> or <GROUPMENTION groupname="Old name" id="11">@"typed"#g11</GROUPMENTION></p></r>'),
                $post(2, '<r><p>See <POSTMENTION discussionid="3" displayname="old name" id="3" number="1">@"typed"#p3</POSTMENTION> and <POSTMENTION discussionid="4" displayname="old name" id="4" number="1">@"typed"#p4</POSTMENTION></p></r>'),
                $post(3, '<t><p>Hidden</p></t>', ['hidden_at' => $now, 'hidden_user_id' => 1]),
                $post(4, '<t><p>Public</p></t>'),
            ],
        ]);
    }

    /**
     * @return array<int|string, string|null> excerpts by discussion ID
     */
    protected function excerpts(?int $actorId): array
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions', $actorId ? ['authenticatedAs' => $actorId] : [])
        );

        $this->assertEquals(200, $response->getStatusCode());

        return array_map(
            fn (array $attributes) => $attributes['firstPostExcerpt'] ?? null,
            array_column(json_decode($response->getBody()->getContents(), true)['data'], 'attributes', 'id')
        );
    }

    public static function actorsWithoutAccess(): array
    {
        return ['guest' => [null], 'member' => [2]];
    }

    #[Test]
    #[DataProvider('actorsWithoutAccess')]
    public function names_the_actor_cannot_see_are_left_out(?int $actorId): void
    {
        $excerpts = $this->excerpts($actorId);

        $this->assertSame('Ask @[not available] or @Helpers', $excerpts[1]);
        $this->assertSame('See [unknown] and admin', $excerpts[2]);
    }

    #[Test]
    public function names_the_actor_can_see_are_kept(): void
    {
        $excerpts = $this->excerpts(1);

        $this->assertSame('Ask @Secrets or @Helpers', $excerpts[1]);
        $this->assertSame('See admin and admin', $excerpts[2]);
    }

    #[Test]
    public function a_hidden_mention_without_a_saved_name_is_left_out(): void
    {
        $this->app();
        $this->database()->table('posts')->where('id', 2)->update([
            'content' => '<r><p>See <POSTMENTION discussionid="3" id="3" number="1" username="toby">@toby#3</POSTMENTION></p></r>',
        ]);

        $this->assertSame('See [unknown]', $this->excerpts(2)[2]);
    }

    #[Test]
    public function names_are_the_current_ones(): void
    {
        $this->app();
        $db = $this->database();
        $db->table('users')->where('id', 2)->update(['username' => 'renamed']);
        $db->table('posts')->where('id', 4)->update(['user_id' => null]);
        $db->table('posts')->where('id', 1)->update([
            'content' => '<r><p>Hi <USERMENTION displayname="normal" id="2">@"normal"#2</USERMENTION> and <USERMENTION displayname="gone" id="99">@"gone"#99</USERMENTION></p></r>',
        ]);

        $excerpts = $this->excerpts(null);

        $this->assertSame('Hi @renamed and @[deleted]', $excerpts[1]);
        $this->assertSame('See [unknown] and [deleted]', $excerpts[2]);
    }

    #[Test]
    public function a_name_that_xml_cannot_hold_does_not_empty_the_excerpt(): void
    {
        $this->app();
        $this->database()->table('groups')->where('id', 11)->update(['name_plural' => "Help\x01ers"]);

        $this->assertSame("Ask @[not available] or @Help\x01ers", $this->excerpts(2)[1]);
    }

    #[Test]
    public function without_the_mentions_extension_hidden_mentions_keep_their_source(): void
    {
        // As in the rendered post, which has no template for them then.
        $this->extensions = ['flarum-sticky'];

        $excerpts = $this->excerpts(2);

        $this->assertSame('Ask @"typed"#g10 or @Helpers', $excerpts[1]);
        $this->assertSame('See @"typed"#p3 and admin', $excerpts[2]);
    }

    #[Test]
    public function first_posts_loaded_after_the_first_lookup_are_checked_too(): void
    {
        $this->app();
        $this->database()->table('posts')->where('id', 1)->update([
            'content' => '<r><p><POSTMENTION discussionid="1" displayname="admin" id="1" number="1">@"admin"#p1</POSTMENTION></p></r>',
        ]);

        $loaded = Discussion::query()->with('firstPost')->findOrFail(2);
        $unloaded = Discussion::query()->findOrFail(1);

        $mentions = new ExcerptMentions(User::query()->findOrFail(2));
        $mentions->add($loaded);
        $mentions->add($unloaded);

        $this->assertTrue($mentions->post(4)?->exists);
        $this->assertNull($mentions->post(3));

        $unloaded->load('firstPost');

        $this->assertTrue($mentions->post(1)?->exists);
    }

    #[Test]
    public function mentions_cost_one_query_per_type_for_the_whole_list(): void
    {
        $this->app();
        $db = $this->database();
        $posts = $db->table('posts')->whereIn('id', [1, 2])->pluck('content', 'id');

        $count = function (array $contents) use ($db): int {
            foreach ($contents as $id => $content) {
                $db->table('posts')->where('id', $id)->update(['content' => $content]);
            }

            $db->flushQueryLog();
            $db->enableQueryLog();
            $this->excerpts(2);
            $queries = count($db->getQueryLog());
            $db->disableQueryLog();

            return $queries;
        };

        $plain = '<t><p>Plain</p></t>';
        $db->table('discussions')->where('id', 4)->update(['is_sticky' => true]);

        // The first request also fills caches.
        $count([1 => $plain, 2 => $plain, 4 => $plain]);
        $baseline = $count([]);

        $this->assertSame($baseline + 1, $count([1 => $posts[1]]));
        // Mentioned posts, then their authors.
        $this->assertSame($baseline + 3, $count([2 => $posts[2]]));
        $this->assertSame($baseline + 4, $count([
            1 => str_replace('</p></r>', ' <USERMENTION displayname="admin" id="1">@"admin"#1</USERMENTION></p></r>', $posts[1]),
        ]));
        $this->assertSame($baseline + 4, $count([
            4 => '<r><p><GROUPMENTION groupname="Mods" id="4">@"Mods"#g4</GROUPMENTION> <POSTMENTION discussionid="1" displayname="admin" id="1" number="1">@"admin"#p1</POSTMENTION> <USERMENTION displayname="normal" id="2">@"normal"#2</USERMENTION></p></r>',
        ]));
    }
}
