<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\User\User;

class RetentionChanged
{
    public function __construct(
        public readonly int $keepDays,
        public readonly int $keepRuns,
        public readonly User $actor,
    ) {
    }
}
