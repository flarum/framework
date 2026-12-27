<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\forum;

use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ErasureRequestsPageTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'processErasure'],
            ],
        ]);
    }

    protected function pageStatus(?int $actorId): int
    {
        $options = $actorId ? ['authenticatedAs' => $actorId] : [];

        return $this->send($this->request('GET', '/erasure-requests', $options))->getStatusCode();
    }

    #[Test]
    public function those_who_process_erasures_can_open_the_page_directly(): void
    {
        $this->assertEquals(200, $this->pageStatus(1));
        $this->assertEquals(200, $this->pageStatus(3));
    }

    #[Test]
    public function members_without_the_permission_cannot_open_the_page(): void
    {
        $this->assertEquals(403, $this->pageStatus(2));
    }

    #[Test]
    public function guests_cannot_open_the_page(): void
    {
        $this->assertEquals(401, $this->pageStatus(null));
    }
}
