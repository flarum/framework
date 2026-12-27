<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Avatar\DriverInterface as AvatarDriverInterface;
use Flarum\User\DisplayName\DriverInterface;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;

class UserTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ]
        ]);

        $this->setting('display_name_driver', 'custom');
    }

    protected function registerTestPreference()
    {
        $this->extend(
            (new Extend\User())
                ->registerPreference('test', 'boolval', true)
        );
    }

    #[Test]
    public function username_display_name_driver_used_by_default()
    {
        $this->app();

        $user = User::find(1);

        $this->assertEquals('admin', $user->displayName);
    }

    #[Test]
    public function can_use_custom_display_name_driver()
    {
        $this->extend(
            (new Extend\User)
                ->displayNameDriver('custom', CustomDisplayNameDriver::class)
        );

        $this->app();

        $user = User::find(1);

        $this->assertEquals('admin@machine.local$$$suffix', $user->displayName);
    }

    #[Test]
    public function default_avatar_driver_returns_null_when_no_avatar_uploaded()
    {
        $this->app();

        $user = User::find(1);

        $this->assertNull($user->avatar_url);
        $this->assertFalse($user->has_uploaded_avatar);
    }

    #[Test]
    public function can_use_custom_avatar_driver()
    {
        $this->setting('avatar_driver', 'custom');

        $this->extend(
            (new Extend\User)
                ->avatarDriver('custom', CustomAvatarDriver::class)
        );

        $this->app();

        $user = User::find(1);

        $this->assertEquals('https://example.com/avatar/1', $user->avatar_url);
    }

    #[Test]
    public function custom_avatar_driver_not_used_when_user_has_uploaded_avatar()
    {
        $this->setting('avatar_driver', 'custom');

        $this->extend(
            (new Extend\User)
                ->avatarDriver('custom', CustomAvatarDriver::class)
        );

        $this->prepareDatabase([
            User::class => [
                ['id' => 1, 'username' => 'admin', 'email' => 'admin@machine.local', 'is_email_confirmed' => 1, 'avatar_url' => 'https://uploaded.example.com/my-avatar.png'],
            ]
        ]);

        $this->app();

        $user = User::find(1);

        $this->assertEquals('https://uploaded.example.com/my-avatar.png', $user->avatar_url);
        $this->assertTrue($user->has_uploaded_avatar);
    }

    #[Test]
    public function user_has_permissions_for_expected_groups_if_no_processors_added()
    {
        $this->app();

        $user = User::find(2);

        $this->assertContains('searchUsers', $user->getPermissions());
    }

    #[Test]
    public function processor_can_restrict_user_groups()
    {
        $this->extend((new Extend\User)->permissionGroups(function (User $user, array $groupIds): array {
            return array_filter($groupIds, function ($id): bool {
                return $id != 3;
            });
        }));

        $this->app();

        $user = User::find(2);

        $this->assertNotContains('searchUsers', $user->getPermissions());
    }

    #[Test]
    public function processor_can_be_invokable_class()
    {
        $this->extend((new Extend\User)->permissionGroups(CustomGroupProcessorClass::class));

        $this->app();

        $user = User::find(2);

        $this->assertNotContains('searchUsers', $user->getPermissions());
    }

    #[Test]
    public function can_add_user_preference()
    {
        $this->registerTestPreference();

        $this->app();

        /** @var User $user */
        $user = User::find(2);
        $this->assertEquals(true, Arr::get($user->preferences, 'test'));
    }

    #[Test]
    public function can_store_user_preference()
    {
        $this->registerTestPreference();

        $this->app();

        /** @var User $user */
        $user = User::find(2);

        $user->setPreference('test', false);

        $this->assertEquals(false, $user->getPreference('test'));
    }

    #[Test]
    public function storing_user_preference_modified_by_transformer()
    {
        $this->registerTestPreference();

        $this->app();

        /** @var User $user */
        $user = User::find(2);

        $user->setPreference('test', []);

        $this->assertEquals(false, $user->getPreference('test'));
    }
}

class CustomDisplayNameDriver implements DriverInterface
{
    public function displayName(User $user): string
    {
        return $user->email.'$$$suffix';
    }
}

class CustomGroupProcessorClass
{
    public function __invoke(User $user, array $groupIds)
    {
        return array_filter($groupIds, function ($id): bool {
            return $id != 3;
        });
    }
}

class CustomAvatarDriver implements AvatarDriverInterface
{
    public function avatarUrl(User $user): ?string
    {
        return 'https://example.com/avatar/'.$user->id;
    }

    public function avatarSrcset(User $user): ?string
    {
        return null;
    }
}
