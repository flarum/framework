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
use Flarum\Group\Group;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class NotificationListQueryCountTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected const NOTIFICATIONS = 8;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-mentions');

        $now = Carbon::now();
        $numbers = range(1, self::NOTIFICATIONS);

        // Notification n is about post 100 + n, which mentions user 10 + n,
        // group 10 + n and post n, by user 20 + n in discussion n. The names
        // stored in the content are stale, to tell that they were looked up.
        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ...array_map(fn (int $id): array => [
                    'id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1,
                ], range(11, 20 + self::NOTIFICATIONS)),
            ],
            Group::class => array_map(fn (int $n): array => [
                'id' => 10 + $n, 'name_singular' => "Group $n", 'name_plural' => "Groups $n",
            ], $numbers),
            Discussion::class => [
                ...array_map(fn (int $n): array => [
                    'id' => $n, 'title' => "Discussion $n", 'slug' => "discussion-$n", 'created_at' => $now, 'last_posted_at' => $now,
                    // Members can't see discussion 1.
                    'is_private' => $n === 1,
                    'user_id' => 20 + $n, 'first_post_id' => $n, 'comment_count' => 1,
                ], $numbers),
                [
                    'id' => 100, 'title' => 'Replies', 'created_at' => $now, 'last_posted_at' => $now,
                    'user_id' => 2, 'first_post_id' => 101, 'comment_count' => self::NOTIFICATIONS,
                ],
            ],
            Post::class => [
                ...array_map(fn (int $n): array => [
                    'id' => $n, 'number' => 1, 'discussion_id' => $n, 'created_at' => $now,
                    'user_id' => 20 + $n, 'type' => 'comment', 'content' => '<t><p>Text</p></t>',
                ], $numbers),
                ...array_map(fn (int $n): array => [
                    'id' => 100 + $n, 'number' => $n, 'discussion_id' => 100, 'created_at' => $now,
                    'user_id' => 2, 'type' => 'comment', 'content' => '<r><p>'.$this->mentions($n).'</p></r>',
                ], $numbers),
            ],
            'post_mentions_user' => array_map(fn (int $n): array => ['post_id' => 100 + $n, 'mentions_user_id' => 10 + $n], $numbers),
            'post_mentions_group' => array_map(fn (int $n): array => ['post_id' => 100 + $n, 'mentions_group_id' => 10 + $n], $numbers),
            'post_mentions_post' => array_map(fn (int $n): array => ['post_id' => 100 + $n, 'mentions_post_id' => $n], $numbers),
            Notification::class => array_map(fn (int $n): array => [
                'user_id' => 2, 'from_user_id' => 10 + $n, 'type' => 'postMentioned', 'subject_id' => 100 + $n, 'created_at' => $now,
            ], $numbers),
        ]);
    }

    protected function mentions(int $n): string
    {
        return '<USERMENTION displayname="Stale" id="'.(10 + $n).'">@"Stale"#'.(10 + $n).'</USERMENTION> '
            .'<GROUPMENTION groupname="Stale" id="'.(10 + $n).'">@"Stale"#g'.(10 + $n).'</GROUPMENTION> '
            .'<POSTMENTION discussionid="'.$n.'" displayname="Stale" id="'.$n.'" number="1">@"Stale"#p'.$n.'</POSTMENTION>';
    }

    // Looking mentions up writes their ids into the SQL rather than binding
    // them, so flarum/testing only warns when that is repeated for each post.
    #[Test]
    public function more_notifications_take_no_more_reads(): void
    {
        // Warm up what is only looked up once.
        $this->listPosts();

        $this->assertCount(count($this->reads(2)), $this->reads(self::NOTIFICATIONS));
    }

    #[Test]
    public function the_mentions_of_the_posts_are_rendered(): void
    {
        $posts = $this->listPosts();

        foreach (range(2, self::NOTIFICATIONS) as $n) {
            $this->assertRendersMentions($n, $posts[100 + $n]);
        }
    }

    #[Test]
    public function a_mentioned_post_the_reader_cannot_see_is_rendered_as_deleted(): void
    {
        $html = $this->listPosts()[101];

        $this->assertStringContainsString('PostMention--deleted', $html);
        $this->assertStringNotContainsString('discussion-1', $html);
        $this->assertStringNotContainsString('user21', $html);
    }

    #[Test]
    public function the_mentions_of_a_hidden_post_are_rendered(): void
    {
        $response = $this->send(
            $this->request('PATCH', '/api/posts/102', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['isHidden' => true]]],
            ])
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->database()->table('post_mentions_user')->where('post_id', 102)->count());

        $this->assertRendersMentions(2, $this->listPosts()[102]);
    }

    #[Test]
    public function posts_without_mentions_look_nothing_up(): void
    {
        $this->app();

        Post::query()->where('discussion_id', 100)->update(['content' => '<t><p>Text</p></t>']);

        $this->listPosts();

        // Counting the posts that mention a post joins by `post_id` instead.
        $this->assertSame([], array_values(preg_grep(
            '/join \S*post_mentions_\w+\S* on \S+ = \S+\bmentions_\w+_id\b/i',
            $this->reads(self::NOTIFICATIONS)
        )));
    }

    protected function assertRendersMentions(int $n, string $html): void
    {
        $this->assertStringContainsString('@user'.(10 + $n), $html);
        $this->assertStringContainsString("@Groups $n", $html);
        $this->assertStringContainsString('user'.(20 + $n), $html);
        $this->assertStringContainsString("$n-discussion-$n/1", $html);
        $this->assertStringNotContainsString('Stale', $html);
        $this->assertStringNotContainsString('--deleted', $html);
    }

    /**
     * Not the writes: the time notifications were read at is only saved when it
     * falls in another second than the last request.
     *
     * @return string[]
     */
    protected function reads(int $limit): array
    {
        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        $this->listPosts($limit);

        return preg_grep('/^select/i', array_column($db->getQueryLog(), 'query'));
    }

    /** @return array<int, string> the HTML of each notification's post */
    protected function listPosts(int $limit = self::NOTIFICATIONS): array
    {
        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
                ->withQueryParams(['page' => ['limit' => $limit]])
        );

        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $body);

        $document = json_decode($body, true);
        $this->assertCount($limit, $document['data']);

        $posts = array_filter($document['included'], fn (array $resource): bool => $resource['type'] === 'posts');

        return array_map(
            fn (array $attributes): string => $attributes['contentHtml'],
            array_column($posts, 'attributes', 'id')
        );
    }
}
