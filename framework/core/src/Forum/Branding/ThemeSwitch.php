<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Branding;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;

/**
 * A setting of the admin's that extensions can decide with the Theme extender.
 */
abstract class ThemeSwitch
{
    public function __construct(
        protected Container $container,
        protected SettingsRepositoryInterface $settings
    ) {
    }

    /**
     * What the last extension to make a choice chose, or null while it is the
     * admin's.
     *
     * @template TKey of string
     * @param TKey $key
     * @return array<TKey|'owner', bool|string|null>|null
     */
    protected function lastChoice(string $binding, string $key): ?array
    {
        foreach (array_reverse($this->container->make($binding)) as $choice) {
            $value = is_bool($choice[$key]) ? $choice[$key] : $this->container->call($choice[$key]);

            if ($value !== null) {
                return [$key => (bool) $value, 'owner' => $choice['owner']];
            }
        }

        return null;
    }
}
