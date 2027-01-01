<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher;

use Flarum\Settings\SettingsRepositoryInterface;

class Credentials
{
    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function areSaved(): bool
    {
        return $this->settings->get('flarum-pusher.app_id')
            && $this->settings->get('flarum-pusher.app_key')
            && $this->settings->get('flarum-pusher.app_secret');
    }
}
