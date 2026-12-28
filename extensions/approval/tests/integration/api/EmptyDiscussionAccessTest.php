<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Approval\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Flags\Flag;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Discussions whose comments are all private have a comment_count of 0.
 *
 * @see https://github.com/flarum/framework/issues/3594
 * @see https://github.com/flarum/framework/issues/5650
 */
class EmptyDiscussionAccessTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval');

        // Stands in for an extension such as fof/byobu, which shows a private discussion to its recipients.
        $this->extend(
            (new Extend\ModelVisibility(Discussion::class))
                ->scope(function (User $actor, Builder $query): void {
                    if (in_array($actor->id, [3, 4])) {
                        $query->orWhereIn('discussions.id', [1, 4, 7]);
                    }
                }, 'viewPrivate')
        );

        $discussion = fn (int $id, bool $approved, bool $private = true): array => ['id' => $id, 'title' => "Discussion $id", 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => $id, 'comment_count' => 0, 'is_approved' => $approved, 'is_private' => $private];
        $post = fn (int $id, int $discussionId, int $number, int $userId, array $state): array => ['id' => $id, 'discussion_id' => $discussionId, 'user_id' => $userId, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'number' => $number, 'created_at' => Carbon::now()] + $state;
        $pending = ['is_approved' => 0, 'is_private' => 1];
        $hidden = ['is_approved' => 1, 'is_private' => 0, 'hidden_at' => Carbon::now()];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'recipient', 'email' => 'recipient@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'approvingrecipient', 'email' => 'approvingrecipient@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'approver', 'email' => 'approver@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                // Approved, then made private by another extension while its first post still awaits approval.
                $discussion(1, true),
                // Awaiting approval, its first post rejected: hiding a pending post approves it silently.
                $discussion(2, false),
                // Awaiting approval, its first post hidden while still pending.
                $discussion(3, false),
                // Made private by another extension, with a pending reply by a recipient.
                $discussion(4, true),
                // Public, its only approved comment hidden, with a pending reply.
                $discussion(5, true, false),
                // Awaiting approval.
                $discussion(6, false),
                // Made private by another extension, whose only comment is private for another reason.
                $discussion(7, true),
            ],
            Post::class => [
                $post(1, 1, 1, 2, $pending),
                $post(2, 2, 1, 2, ['is_approved_silently' => 1] + $hidden),
                $post(3, 3, 1, 2, ['hidden_at' => Carbon::now()] + $pending),
                $post(4, 4, 1, 2, $pending),
                $post(5, 4, 2, 3, $pending),
                $post(6, 5, 1, 2, $hidden),
                $post(7, 5, 2, 3, $pending),
                $post(8, 6, 1, 2, $pending),
                $post(9, 7, 1, 2, ['is_approved' => 1, 'is_private' => 1]),
            ],
            Flag::class => [
                ['id' => 1, 'post_id' => 1, 'type' => 'approval', 'user_id' => null, 'created_at' => Carbon::now()],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Approver', 'name_plural' => 'Approvers', 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => 4, 'group_id' => 10],
                ['user_id' => 5, 'group_id' => 10],
            ],
            'group_permission' => [
                ['group_id' => 10, 'permission' => 'discussion.approvePosts'],
                ['group_id' => 10, 'permission' => 'discussion.viewFlags'],
            ],
        ]);
    }

    public static function visibility(): array
    {
        return [
            'recipient who may not approve, pending first post' => [3, 1, false],
            'recipient who may approve, pending first post' => [4, 1, true],
            'approver who is not a recipient, pending first post' => [5, 1, false],
            'approver, rejected first post' => [5, 2, false],
            'approver, hidden pending first post' => [5, 3, false],
            'recipient who wrote a pending reply' => [3, 4, true],
            'approver, public discussion with a pending reply' => [5, 5, false],
            'reply author, public discussion with a pending reply' => [3, 5, false],
            'approver, discussion awaiting approval' => [5, 6, true],
            'recipient who may approve, approved private comment' => [4, 7, false],
        ];
    }

    #[Test]
    #[DataProvider('visibility')]
    public function discussion_is_visible_only_to_those_who_may_see_it_and_act_on_a_pending_comment(int $actorId, int $discussionId, bool $canSee)
    {
        $response = $this->send(
            $this->request('GET', "/api/discussions/$discussionId", ['authenticatedAs' => $actorId])
        );

        $this->assertEquals($canSee ? 200 : 404, $response->getStatusCode(), $response->getBody()->getContents());

        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => $actorId])
        );

        $ids = Arr::pluck(json_decode($response->getBody()->getContents(), true)['data'], 'id');

        $canSee ? $this->assertContains((string) $discussionId, $ids) : $this->assertNotContains((string) $discussionId, $ids);
    }

    #[Test]
    public function approval_flag_is_listed_only_for_a_recipient_who_may_approve()
    {
        $flags = fn (int $actorId) => Arr::pluck(json_decode($this->send(
            $this->request('GET', '/api/flags', ['authenticatedAs' => $actorId])
        )->getBody()->getContents(), true)['data'] ?? [], 'id');

        $this->assertEquals(['1'], $flags(4));
        $this->assertEquals([], $flags(5));
    }
}
