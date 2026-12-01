<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mcp\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Flags\Flag;
use Flarum\Mcp\Testing\IssuesOAuthTokens;
use Flarum\Mcp\Testing\McpTestCase;
use Flarum\Post\Post;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ReadOnlyModeTest extends McpTestCase
{
    use IssuesOAuthTokens;

    private const MESSAGE = 'The forum is read only for now, so nothing can be changed. Reading still works.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags');

        $this->setting('maintenance_mode', 'read_only');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Discussion::class => [
                ['id' => 1, 'title' => 'Still readable', 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1, 'last_post_number' => 1, 'created_at' => Carbon::now()->subDay()],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>', 'created_at' => Carbon::now()->subDay()],
            ],
            'flags' => [
                ['id' => 1, 'post_id' => 1, 'user_id' => 2, 'type' => 'user', 'reason' => 'spam', 'created_at' => '2026-01-01 00:00:00'],
            ],
            'notifications' => [
                ['id' => 1, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 1, 'from_user_id' => 1, 'read_at' => null, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function reads_still_work(): void
    {
        $read = $this->toolOutput($this->callTool('read_discussion', ['id' => '1'], $this->bearer($this->developerToken(2))));

        $this->assertSame('Still readable', $read['discussion']['title']);
        $this->assertSame('Hello', $read['posts'][0]['content']);
    }

    #[Test]
    public function reads_still_work_for_an_app_signed_in_with_oauth(): void
    {
        $this->setUpOAuth();

        $read = $this->toolOutput($this->callTool('read_discussion', ['id' => '1'], $this->bearer($this->issueOAuthToken('mcp:read'))));

        $this->assertSame('Still readable', $read['discussion']['title']);
    }

    #[Test]
    public function a_write_through_the_api_is_refused(): void
    {
        $reply = $this->toolOutput($this->callTool('reply_to_discussion', ['discussionId' => '1', 'content' => 'Refused'], $this->bearer($this->developerToken(2))), expectError: true);

        $this->assertSame(self::MESSAGE, $reply['error']);
        $this->assertSame(1, Post::query()->count());
    }

    #[Test]
    public function a_write_through_a_command_is_refused(): void
    {
        // Dismissing flags needs only the `viewFlags` ability, which read-only mode keeps.
        $dismiss = $this->toolOutput($this->callTool('dismiss_flags', ['postId' => '1'], $this->bearer($this->developerToken(1))), expectError: true);

        $this->assertSame(self::MESSAGE, $dismiss['error']);
        $this->assertSame(1, Flag::query()->count());
    }

    #[Test]
    public function notifications_can_still_be_marked_read(): void
    {
        $auth = $this->bearer($this->developerToken(2));

        $this->assertSame(['marked' => 'all'], $this->toolOutput($this->callTool('mark_notifications_read', [], $auth)));
        $this->assertNotNull($this->database()->table('notifications')->where('id', 1)->value('read_at'));
    }
}
