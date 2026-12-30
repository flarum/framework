<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\User\User;

/** An admin deleted what is no longer kept of old runs: $removed copies and run folders, $freed bytes. Not dispatched for the automatic tidying. */
class CopiesPruned
{
    public function __construct(
        public readonly int $removed,
        public readonly int $freed,
        public readonly User $actor,
    ) {
    }
}
