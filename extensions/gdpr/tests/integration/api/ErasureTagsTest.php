<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted;
use Flarum\Extend;
use Flarum\Gdpr\Data\Posts;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\Extend\BindInlineTransactionsManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ErasureTagsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    #[Test]
    public function deleting_a_tag_during_dispatch_does_not_interrupt_the_remaining_discussion_events(): void
    {
        $this->extension('flarum-tags', 'flarum-gdpr');

        $shared = [];
        $this->extend(
            new BindInlineTransactionsManager(),
            (new Extend\Event())->listen(Deleted::class, function (Deleted $event) use (&$shared) {
                $discussion = $event->discussion;
                $shared[$discussion->id] = $discussion->tags->find(1);

                if ($discussion->id === 1) {
                    Tag::query()->whereKey(2)->delete();
                }
            })
        );

        $at = Carbon::parse('2026-01-01 00:00:00');
        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Discussion::class => [
                ['id' => 1, 'title' => 'First', 'user_id' => 2, 'first_post_id' => 1, 'last_post_id' => 1, 'created_at' => $at],
                ['id' => 2, 'title' => 'Second', 'user_id' => 2, 'first_post_id' => 2, 'last_post_id' => 2, 'created_at' => $at],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t>First</t>', 'created_at' => $at],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t>Second</t>', 'created_at' => $at],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'Shared', 'slug' => 'shared', 'discussion_count' => 2],
                ['id' => 2, 'name' => 'Extra', 'slug' => 'extra', 'discussion_count' => 1],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 2],
            ],
        ]);

        $this->app();
        $posts = resolve(TaggedDiscussionPosts::class, ['user' => User::findOrFail(2), 'erasureRequest' => null]);
        $posts->delete();

        $this->assertSame([1, 2], $posts->refreshed);
        $this->assertSame([1, 2], $posts->deleted);
        $this->assertSame([1, 2], array_keys($shared));
        $this->assertSame($shared[1], $shared[2]);
        $this->assertNull(Tag::find(2));
        $this->assertEquals(0, Tag::findOrFail(1)->discussion_count);
    }
}

class TaggedDiscussionPosts extends Posts
{
    public array $refreshed = [];
    public array $deleted = [];

    protected function refreshDiscussion(Discussion $discussion): void
    {
        $this->refreshed[] = $discussion->id;
        parent::refreshDiscussion($discussion);
    }

    protected function deleteDiscussion(Discussion $discussion): void
    {
        $this->deleted[] = $discussion->id;
        parent::deleteDiscussion($discussion);
    }
}
