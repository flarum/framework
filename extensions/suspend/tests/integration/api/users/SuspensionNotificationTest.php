<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Suspend\Tests\integration\api\users;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Mail\Event\EmailSendFailed;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Job\SendNotificationsJob;
use Flarum\Notification\Notification;
use Flarum\Suspend\Notification\UserSuspendedBlueprint;
use Flarum\Suspend\Notification\UserUnsuspendedBlueprint;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

class SuspensionNotificationTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-suspend');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    #[DataProvider('suspensionEnds')]
    public function alert_tells_when_the_suspension_was_made_and_when_it_ends(string $until): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $this->suspend(['suspendedUntil' => $until]);

        $content = $this->alertContent();

        $this->assertTrue(Carbon::parse($until)->equalTo($content['suspendedUntil']));
        $this->assertTrue(Carbon::now()->equalTo($content['suspendedAt']));
    }

    public static function suspensionEnds(): array
    {
        return [
            'limited' => ['2026-12-08T12:00:00+00:00'],
            'indefinite' => ['2038-01-01T00:00:00+00:00'],
            'indefinite before 2016' => ['9999-11-08T12:00:00+00:00'],
        ];
    }

    #[Test]
    public function every_change_to_a_suspension_alerts_again(): void
    {
        $until = '2038-01-01T00:00:00+00:00';

        $this->suspend(['suspendedUntil' => $until]);
        $this->suspend(['suspendReason' => 'Edited reason']);
        $this->suspend(['suspendMessage' => 'Edited message']);
        $this->suspend(['suspendedUntil' => null]);
        $this->suspend(['suspendedUntil' => $until]);

        $alerts = Notification::query()->where('user_id', 2)->where('is_deleted', false);

        $this->assertSame(4, $alerts->clone()->where('type', 'userSuspended')->count());
        $this->assertSame(1, $alerts->clone()->where('type', 'userUnsuspended')->count());
    }

    /**
     * The email goes out before the user is saved.
     */
    #[Test]
    public function a_member_can_be_suspended_and_unsuspended_while_the_mail_server_is_down(): void
    {
        $this->setting('mail_driver', 'smtp');
        $this->setting('mail_host', '127.0.0.1');
        $this->setting('mail_port', '1');

        $failed = [];
        $this->extend((new Extend\Event())->listen(EmailSendFailed::class, function (EmailSendFailed $event) use (&$failed): void {
            $failed[] = $event->recipient?->email;
        }));

        $this->suspend(['suspendedUntil' => '2038-01-01T00:00:00+00:00']);
        $this->assertNotNull(User::query()->findOrFail(2)->suspended_until);

        $this->suspend(['suspendedUntil' => null]);
        $this->assertNull(User::query()->findOrFail(2)->suspended_until);
        $this->assertSame(['normal@machine.local', 'normal@machine.local'], $failed);
    }

    /**
     * @param class-string<BlueprintInterface> $class
     */
    #[Test]
    #[DataProvider('blueprints')]
    public function a_queued_alert_keeps_its_data_and_is_stored_once(string $class): void
    {
        $this->app();

        $user = User::query()->findOrFail(2);
        $user->suspended_until = Carbon::parse('2026-12-08 12:00:00');

        $blueprint = new $class($user);
        $data = json_encode($blueprint->getData());
        $payload = serialize(new SendNotificationsJob($blueprint, [$user]));

        $user->suspended_until = null;
        Carbon::setTestNow(Carbon::now()->addHour());

        unserialize($payload)->handle();
        unserialize($payload)->handle();

        $stored = Notification::matchingBlueprint($blueprint)->get();

        $this->assertCount(1, $stored);
        $this->assertJsonStringEqualsJsonString($data, json_encode($stored[0]->data));
    }

    /**
     * @param class-string<BlueprintInterface> $class
     */
    #[Test]
    #[DataProvider('blueprints')]
    public function an_alert_queued_before_the_update_is_still_sent(string $class): void
    {
        $this->app();

        $user = User::query()->findOrFail(2);

        // Like a job from before the data was captured: unserializing skips the constructor.
        $blueprint = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $blueprint->user = $user;

        unserialize(serialize(new SendNotificationsJob($blueprint, [$user])))->handle();

        $this->assertSame(1, Notification::query()->where('type', $class::getType())->count());
        $this->assertNull($this->alertContent());
    }

    public static function blueprints(): array
    {
        return [
            'suspended' => [UserSuspendedBlueprint::class],
            'unsuspended' => [UserUnsuspendedBlueprint::class],
        ];
    }

    protected function suspend(array $attributes): void
    {
        $response = $this->send(
            $this->request('PATCH', '/api/users/2', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'users', 'id' => '2', 'attributes' => $attributes]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    protected function alertContent(): mixed
    {
        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        return json_decode($body, true)['data'][0]['attributes']['content'];
    }
}
