<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Lock\Tests\integration;

use Carbon\Carbon;
use Flarum\Audit\Testing\BuildsAuditRequests;
use Flarum\Audit\Testing\InteractsWithAuditLog;
use Flarum\Discussion\Discussion;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class AuditTest extends TestCase
{
    use InteractsWithAuditLog;
    use BuildsAuditRequests;

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->tearDownAuditLog();
        }
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpAuditLog();

        $this->extension('flarum-audit', 'flarum-lock');

        $date = Carbon::parse('2021-01-01T12:00:00+00:00');

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'A', 'created_at' => $date],
                ['id' => 2, 'title' => 'B', 'created_at' => $date, 'is_locked' => true],
            ],
        ]);
    }

    #[Test]
    public function lock()
    {
        $this->sendSuccessfulRequest('PATCH', '/api/discussions/1', [
            'json' => [
                'data' => [
                    'attributes' => [
                        'isLocked' => true,
                    ],
                ],
            ],
        ]);

        $this->assertLogExists('discussion.locked', [
            'discussion_id' => 1,
        ]);
    }

    #[Test]
    public function unlock()
    {
        $this->sendSuccessfulRequest('PATCH', '/api/discussions/2', [
            'json' => [
                'data' => [
                    'attributes' => [
                        'isLocked' => false,
                    ],
                ],
            ],
        ]);

        $this->assertLogExists('discussion.unlocked', [
            'discussion_id' => 2,
        ]);
    }

    #[Test]
    public function creating_an_unlocked_discussion_is_not_logged_as_an_unlock()
    {
        $this->sendSuccessfulRequest('POST', '/api/discussions', [
            'json' => [
                'data' => [
                    'attributes' => [
                        'title' => 'A new discussion',
                        'content' => 'Hello',
                        'isLocked' => false,
                    ],
                ],
            ],
        ], 201);

        $this->assertLogDoesntExist('discussion.unlocked');
    }
}
