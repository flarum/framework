<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\User\User;

/** $url is redacted as well as can be told: a key in an unusual place is still in it. Keep it to admins. */
class RepositoryAdded
{
    public function __construct(
        public readonly string $type,
        public readonly string $url,
        public readonly User $actor,
    ) {
    }
}
