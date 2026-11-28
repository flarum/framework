<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Listener;

use Flarum\Settings\Event\Deserializing;

/**
 * The admin payload otherwise carries every setting to the browser.
 */
class RemoveAppSecretFromAdminPayload
{
    public function handle(Deserializing $event): void
    {
        unset($event->settings['flarum-realtime.app-secret']);
    }
}
