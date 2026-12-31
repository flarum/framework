<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Branding;

class PhoneHeaderLogo extends ThemeSwitch
{
    public const SETTING = 'phone_header_logo';

    public function shown(): bool
    {
        return $this->forced()['show'] ?? (bool) $this->settings->get(self::SETTING);
    }

    /**
     * @return array{show: bool, owner: string|null}|null
     */
    public function forced(): ?array
    {
        return $this->lastChoice('flarum.theme.phone_header_logo', 'show');
    }
}
