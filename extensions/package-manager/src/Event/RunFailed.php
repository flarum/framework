<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

/** It stopped with an error, in $run->error, and has not been put back. The actor is who started it. */
class RunFailed extends RunEvent
{
}
