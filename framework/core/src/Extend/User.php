<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extend;

use Flarum\Extension\Extension;
use Flarum\User\DisplayName\DriverInterface;
use Flarum\User\User as FlarumUser;
use Illuminate\Contracts\Container\Container;

class User implements ExtenderInterface
{
    private array $displayNameDrivers = [];
    private array $avatarDrivers = [];
    private array $groupProcessors = [];
    private array $preferences = [];

    /**
     * Add a display name driver.
     *
     * @param string $identifier: Identifier for display name driver. E.g. 'username' for UserNameDriver
     * @param class-string<DriverInterface> $driver: ::class attribute of driver class, which must implement Flarum\User\DisplayName\DriverInterface
     */
    public function displayNameDriver(string $identifier, string $driver): self
    {
        $this->displayNameDrivers[$identifier] = $driver;

        return $this;
    }

    /**
     * Add an avatar driver.
     *
     * @param string $identifier: Identifier for avatar driver. E.g. 'gravatar' for GravatarDriver
     * @param class-string<\Flarum\User\Avatar\DriverInterface> $driver: ::class attribute of driver class, which must implement Flarum\User\Avatar\DriverInterface
     */
    public function avatarDriver(string $identifier, string $driver): self
    {
        $this->avatarDrivers[$identifier] = $driver;

        return $this;
    }

    /**
     * Dynamically process a user's list of groups when calculating permissions.
     * This can be used to give a user permissions for groups they aren't actually in, based on context.
     * It will not change the group badges displayed for the user.
     *
     * @param (callable(\Flarum\User\User $user, int[] $groupIds): int[])|class-string $callback
     *
     * The callable can be a closure or invokable class, and should accept:
     * - \Flarum\User\User $user: the user in question.
     * - array $groupIds: an array of ids for the groups the user belongs to.
     *
     * The callable should return:
     * - array $groupIds: an array of ids for the groups the user belongs to.
     */
    public function permissionGroups(callable|string $callback): self
    {
        $this->groupProcessors[] = $callback;

        return $this;
    }

    /**
     * Register a new user preference.
     *
     * @param mixed|null $default
     */
    public function registerPreference(string $key, ?callable $transformer = null, mixed $default = null): self
    {
        $this->preferences[$key] = ['transformer' => $transformer, 'default' => $default];

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend('flarum.user.display_name.supported_drivers', function ($existingDrivers): array {
            return array_merge($existingDrivers, $this->displayNameDrivers);
        });

        $container->extend('flarum.user.avatar.supported_drivers', function ($existingDrivers): array {
            return array_merge($existingDrivers, $this->avatarDrivers);
        });

        $container->extend('flarum.user.group_processors', function ($existingRelations): array {
            return array_merge($existingRelations, $this->groupProcessors);
        });

        foreach ($this->preferences as $key => $preference) {
            FlarumUser::registerPreference($key, $preference['transformer'], $preference['default']);
        }
    }
}
