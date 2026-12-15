<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Post;

use Flarum\Post\Post;
use Flarum\Testing\unit\TestCase;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\Test;

class VisibilityTest extends TestCase
{
    #[Test]
    public function a_visibility_retry_replays_the_change_and_discards_failed_events(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(0);
        $post = $this->getMockBuilder(Post::class)
            ->onlyMethods(['getConnection', 'withDiscussionLock', 'syncOriginalFromLock', 'newModelQuery', 'performUpdate'])
            ->getMock();
        $post->method('getConnection')->willReturn($db);
        $post->method('newModelQuery')->willReturn($this->createStub(Builder::class));
        $post->exists = true;
        $post->setRawAttributes(['is_private' => false], true);
        $post->is_private = true;
        $post->expects($this->exactly(2))->method('performUpdate')->willReturnCallback(function () use ($post) {
            $this->assertTrue($post->is_private);
            $post->raise(new \stdClass());

            return true;
        });
        $post->expects($this->once())->method('withDiscussionLock')
            ->with($this->anything(), Post::CONFLICT_ATTEMPTS)
            ->willReturnCallback(function ($save) {
                // Simulate a conflict at commit, after save synced the model.
                $save();

                return $save();
            });

        $this->assertTrue($post->save());
        $this->assertCount(1, $post->releaseEvents());
    }
}
