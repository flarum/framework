<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Embed\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;

abstract class EmbedTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-embed');

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Embedded', 'user_id' => 1, 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'comment_count' => 1, 'first_post_id' => 1, 'last_post_number' => 1, 'is_private' => false],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>', 'created_at' => Carbon::now(), 'number' => 1],
            ],
        ]);
    }
}
