<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\discussions;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted;
use Flarum\Http\RequestUtil;
use Flarum\Post\Event\Deleted as PostDeleted;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tobyz\JsonApiServer\JsonApi;

class DeletionTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => __CLASS__, 'created_at' => Carbon::now()->toDateTimeString(), 'user_id' => 2],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now()->toDateTimeString(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>'],
            ],
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    #[Test]
    public function admin_can_delete()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/discussions/1', [
                'authenticatedAs' => 1,
                'json' => [],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());

        // Ensure both the discussion and the corresponding post are deleted
        $this->assertNull($this->database()->table('discussions')->find(1), 'Discussion exists in the DB');
        $this->assertNull($this->database()->table('posts')->find(1), 'Post exists in the DB');
    }

    #[Test]
    public function a_stale_direct_delete_does_not_announce_a_discussion_already_removed_by_its_only_post(): void
    {
        $container = $this->app()->getContainer();
        $discussion = Discussion::findOrFail(1);
        $deletions = [];
        $container->make(Dispatcher::class)->listen(Deleted::class, function (Deleted $event) use (&$deletions): void {
            $deletions[] = $event->discussion->id;
        });

        $this->assertSame(204, $this->send(
            $this->request('DELETE', '/api/posts/1', ['authenticatedAs' => 1])
        )->getStatusCode());

        $request = RequestUtil::withActor($this->request('DELETE', '/api/discussions/1'), User::findOrFail(1));
        $context = new Context(new JsonApi(), $request);
        $container->make(DiscussionResource::class)->deleteAction($discussion, $context);

        $this->assertEquals([1], $deletions);
    }

    public static function deletionPaths(): array
    {
        return [['/api/posts/1'], ['/api/discussions/1']];
    }

    #[Test]
    #[DataProvider('deletionPaths')]
    public function rolling_back_deletion_does_not_dispatch_events(string $path): void
    {
        $events = [];
        $this->app()->getContainer()->make(Dispatcher::class)->listen([Deleted::class, PostDeleted::class], function (object $event) use (&$events): void {
            $events[] = $event;
        });

        $database = $this->database();
        $database->beginTransaction();

        try {
            $response = $this->send($this->request('DELETE', $path, ['authenticatedAs' => 1]));
            $this->assertSame(204, $response->getStatusCode());
            $this->assertNull(Discussion::find(1));
        } finally {
            $database->rollBack();
        }

        $this->assertNotNull(Discussion::find(1));
        $this->assertNotNull(Post::find(1));
        $this->assertSame([], $events);
    }
}
