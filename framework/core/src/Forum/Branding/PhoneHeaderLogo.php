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

class PhoneHeaderLogo
{
    public const SETTING = 'phone_header_logo';

    public function __construct(
        protected Container $container,
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function shown(): bool
    {
        return $this->forced()['show'] ?? (bool) $this->settings->get(self::SETTING);
    }

    /**
     * What the last extension to make a choice with the Theme extender chose,
     * or null while it is the admin's.
     *
     * @return array{show: bool, owner: string|null}|null
     */
    public function forced(): ?array
    {
        foreach (array_reverse($this->container->make('flarum.theme.phone_header_logo')) as ['show' => $show, 'owner' => $owner]) {
            if (! is_bool($show)) {
                $show = $this->container->call($show);
            }

            if ($show !== null) {
                return ['show' => (bool) $show, 'owner' => $owner];
            }
        }

        return null;
    }
}
