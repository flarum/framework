<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Branding\Listener;

use Flarum\Forum\Branding\AppIcon;
use Flarum\Settings\Event\Saving;

class RedrawAppIcon
{
    public function __construct(
        protected AppIcon $appIcon
    ) {
    }

    public function handle(Saving $event): void
    {
        if (isset($event->settings['app_icon_background'])) {
            $this->appIcon->draw($event->settings['app_icon_background'] ?: '#ffffff');
        }
    }
}
