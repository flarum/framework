<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\posts;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Revised;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class UpdateTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion with post', 'created_at' => Carbon::now()->toDateTimeString(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1, 'is_private' => 0],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now()->toDateTimeString(), 'user_id' => 2, 'type' => 'comment', 'content' => null],
            ],
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    #[Test]
    public function revising_a_post_with_null_content_does_not_throw(): void
    {
        // Regression test for #4606. Posts can have NULL content (legacy
        // imports, extension-created posts that don't set content). When
        // such a post is edited, CommentPost::revise() raises a Revised
        // event with $oldContent = null, but Revised's constructor types
        // $oldContent as non-nullable string — TypeError.
        $this->app();

        /** @var CommentPost $post */
        $post = CommentPost::find(1);
        $this->assertNull($post->content);

        $actor = User::find(2);

        $post->revise('<t><p>new content</p></t>', $actor);

        $post->save();

        $this->assertSame('<t><p>new content</p></t>', $post->refresh()->content);
    }

    #[Test]
    public function revising_a_post_with_null_content_raises_revised_event(): void
    {
        // Listeners that subscribed before the fix should still receive a
        // Revised event when the post's old content was null. The event is
        // the only way to know an edit happened, so dropping it would
        // silently break audit/log/index extensions.
        $this->app();

        $post = CommentPost::find(1);
        $actor = User::find(2);
        $post->revise('<t><p>new content</p></t>', $actor);

        $events = $post->releaseEvents();
        $revised = array_filter($events, fn ($e): bool => $e instanceof Revised);

        $this->assertCount(1, $revised, 'Revised event was not raised.');
        $this->assertSame('', array_values($revised)[0]->oldContent, 'oldContent should be coalesced to empty string when the original was null.');
    }

    public static function blankContent(): array
    {
        return [
            'empty string' => [''],
            'whitespace' => ['   '],
        ];
    }

    #[Test]
    #[DataProvider('blankContent')]
    public function a_post_cant_be_edited_to_blank(string $content): void
    {
        $this->app();
        Post::query()->whereKey(1)->update(['content' => '<t><p>original</p></t>']);

        $response = $this->send(
            $this->request('PATCH', '/api/posts/1', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['content' => $content]]],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());

        $post = CommentPost::find(1);

        $this->assertEquals('<t><p>original</p></t>', $post->parsed_content);
        $this->assertNull($post->edited_at);
    }

    #[Test]
    public function a_post_with_no_content_can_still_be_hidden(): void
    {
        $response = $this->send(
            $this->request('PATCH', '/api/posts/1', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['isHidden' => true]]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull(CommentPost::find(1)->hidden_at);
    }
}
