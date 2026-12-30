<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\User\User;

class StabilityChanged
{
    public function __construct(
        public readonly string $minimumStability,
        public readonly bool $preferStable,
        public readonly User $actor,
    ) {
    }
}
