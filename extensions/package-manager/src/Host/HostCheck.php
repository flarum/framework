<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Host;

/** Something an extension checks about this forum: see Extend\ExtensionManager::hostCheck(). */
interface HostCheck
{
    /**
     * Asked each time the admin page loads or refreshes, and before anything is
     * installed, updated or removed: keep it quick, and cache what isn't.
     */
    public function check(): HostCheckResult;
}
