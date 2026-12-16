<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Lock\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class LockTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-lock');

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'A', 'created_at' => Carbon::now(), 'user_id' => null],
                ['id' => 2, 'title' => 'B', 'created_at' => Carbon::now(), 'user_id' => null, 'is_locked' => true],
            ],
        ]);
    }

    #[Test]
    public function discussion_without_author_can_be_locked()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['isLocked' => true]]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue((bool) $this->database()->table('discussions')->find(1)->is_locked);
    }

    #[Test]
    public function discussion_without_author_can_be_unlocked()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/discussions/2', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['isLocked' => false]]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertFalse((bool) $this->database()->table('discussions')->find(2)->is_locked);
    }
}
