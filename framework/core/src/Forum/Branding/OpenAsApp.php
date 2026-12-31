<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Branding;

class OpenAsApp extends ThemeSwitch
{
    public const SETTING = 'open_as_app';

    public function enabled(): bool
    {
        return $this->forced()['open'] ?? (bool) $this->settings->get(self::SETTING);
    }

    /**
     * @return array{open: bool, owner: string|null}|null
     */
    public function forced(): ?array
    {
        return $this->lastChoice('flarum.theme.open_as_app', 'open');
    }
}
