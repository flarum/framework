<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\User;

use Flarum\User\Event\EmailChanged;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChangeEmailTest extends TestCase
{
    #[Test]
    public function each_event_keeps_the_addresses_for_that_change(): void
    {
        $user = new User();
        $user->email = 'first@example.com';

        $user->changeEmail('second@example.com');
        $user->changeEmail('second@example.com');
        $user->changeEmail('third@example.com');

        $events = $user->releaseEvents();
        $this->assertCount(2, $events);
        $this->assertContainsOnlyInstancesOf(EmailChanged::class, $events);
        $this->assertSame('first@example.com', $events[0]->oldEmail);
        $this->assertSame('second@example.com', $events[0]->newEmail);
        $this->assertSame('second@example.com', $events[1]->oldEmail);
        $this->assertSame('third@example.com', $events[1]->newEmail);
    }
}
