<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\discussions;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Saving;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class UpdateWithHiddenTagsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');
        $this->extend(
            (new Extend\ModelVisibility(Tag::class))
                ->scope(function (User $actor, Builder $query): void {
                    if (! $actor->isAdmin()) {
                        $query->where('tags.slug', 'not like', 'hidden-%');
                    }
                })
        );

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Tag::class => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'position' => 0],
                ['id' => 2, 'name' => 'Feedback', 'slug' => 'feedback', 'position' => 1],
                ['id' => 3, 'name' => 'Question', 'slug' => 'question', 'position' => null],
                ['id' => 4, 'name' => 'Secret', 'slug' => 'hidden-restricted', 'position' => null, 'is_restricted' => true],
                ['id' => 5, 'name' => 'Secret primary', 'slug' => 'hidden-primary', 'position' => 2],
                ['id' => 6, 'name' => 'Visible child', 'slug' => 'visible-child', 'position' => 0, 'parent_id' => 5],
                ['id' => 7, 'name' => 'Secret child', 'slug' => 'hidden-child', 'position' => 0, 'parent_id' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'discussion.tag'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag4.viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag4.discussion.tag'],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion', 'user_id' => 1, 'comment_count' => 1, 'first_post_id' => 1, 'last_post_id' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t>Text</t>'],
            ],
        ]);
    }

    #[Test]
    public function saving_the_visible_tags_keeps_the_hidden_ones(): void
    {
        $this->discussionHasTags([1, 4]);

        $response = $this->retag([1]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([1, 4], $this->storedTags());
        $this->assertSame(404, $this->send($this->request('GET', '/api/discussions/1'))->getStatusCode());
    }

    #[Test]
    public function saving_without_changing_the_visible_tags_is_not_a_tag_change(): void
    {
        $this->discussionHasTags([1, 3, 4]);

        $response = $this->retag([3, 1]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([1, 3, 4], $this->storedTags());
        $this->assertSame([], $this->taggedEvents());
    }

    #[Test]
    public function a_visible_child_of_a_hidden_parent_can_be_saved(): void
    {
        $this->setting('flarum-tags.min_primary_tags', 0);
        $this->discussionHasTags([5, 6]);

        $response = $this->retag([6, 3]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([3, 5, 6], $this->storedTags());
    }

    #[Test]
    public function a_parent_cannot_be_removed_while_its_hidden_child_remains(): void
    {
        $this->discussionHasTags([1, 7]);

        $response = $this->retag([2]);
        $body = (string) $response->getBody();

        $this->assertSame(422, $response->getStatusCode(), $body);
        $this->assertStringContainsString('General', $body);
        $this->assertStringNotContainsString('Secret child', $body);
        $this->assertSame([1, 7], $this->storedTags());
    }

    #[Test]
    public function changing_the_visible_tags_records_only_that_change(): void
    {
        $this->discussionHasTags([1, 4]);

        $response = $this->retag([2]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([2, 4], $this->storedTags());

        $document = json_decode((string) $response->getBody(), true);
        $this->assertSame(['2'], array_column($document['data']['relationships']['tags']['data'], 'id'));
        $this->assertSame(['2'], array_column($document['included'], 'id'));

        $events = $this->taggedEvents();
        $this->assertCount(1, $events);
        $this->assertEqualsCanonicalizing([1, 4], $events[0][0]);
        $this->assertEqualsCanonicalizing([2, 4], $events[0][1]);
    }

    #[Test]
    public function hidden_tags_do_not_count_towards_the_tag_limits(): void
    {
        $this->discussionHasTags([1, 5]);

        $response = $this->retag([2]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([2, 5], $this->storedTags());
    }

    #[Test]
    public function an_actor_who_sees_every_tag_can_remove_them(): void
    {
        $this->discussionHasTags([1, 4]);

        $response = $this->retag([1], 1);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([1], $this->storedTags());
    }

    #[Test]
    public function a_hidden_tag_still_decides_who_can_change_the_tags(): void
    {
        $this->discussionHasTags([1, 4]);
        $this->app();
        $this->database()->table('group_permission')->where('permission', 'tag4.discussion.tag')->delete();

        $response = $this->retag([2]);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([1, 4], $this->storedTags());
    }

    #[Test]
    public function a_hidden_tag_removed_by_someone_else_during_the_save_stays_removed(): void
    {
        $this->discussionHasTags([1, 4]);
        $this->extend(
            (new Extend\Event())->listen(Saving::class, function (): void {
                $this->database()->table('discussion_tag')->where('tag_id', 4)->delete();
            })
        );

        $response = $this->retag([2]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([2], $this->storedTags());
    }

    #[Test]
    public function an_unchanged_child_of_a_hidden_parent_can_be_saved(): void
    {
        $this->discussionHasTags([5, 6]);

        $response = $this->retag([6]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([5, 6], $this->storedTags());
        $this->assertSame([], $this->taggedEvents());
    }

    #[Test]
    public function a_hidden_tag_does_not_meet_the_minimum(): void
    {
        $this->discussionHasTags([5, 6]);

        $response = $this->retag([6, 3]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([5, 6], $this->storedTags());
    }

    #[Test]
    public function adding_a_tag_without_permission_is_refused_before_a_hidden_child_is_considered(): void
    {
        $this->prepareDatabase([
            Tag::class => [
                ['id' => 8, 'name' => 'Staff', 'slug' => 'staff', 'position' => 3, 'is_restricted' => true],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag8.viewForum'],
            ],
        ]);
        $this->discussionHasTags([1, 7]);

        $response = $this->retag([8]);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([1, 7], $this->storedTags());
    }

    protected function discussionHasTags(array $tagIds): void
    {
        $this->prepareDatabase([
            'discussion_tag' => array_map(fn (int $id): array => ['discussion_id' => 1, 'tag_id' => $id], $tagIds),
        ]);
    }

    protected function retag(array $tagIds, int $actorId = 2): ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => $actorId,
                'json' => ['data' => ['relationships' => ['tags' => [
                    'data' => array_map(fn (int $id): array => ['type' => 'tags', 'id' => (string) $id], $tagIds),
                ]]]],
            ])->withQueryParams(['include' => 'tags'])
        );
    }

    /** @return int[] */
    protected function storedTags(): array
    {
        return $this->database()->table('discussion_tag')->where('discussion_id', 1)->orderBy('tag_id')->pluck('tag_id')->map(intval(...))->all();
    }

    protected function taggedEvents(): array
    {
        return $this->database()->table('posts')->where('type', 'discussionTagged')->pluck('content')->map(fn (string $content): array => json_decode($content, true))->all();
    }
}
