<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\User\User;

class CredentialRemoved
{
    public function __construct(
        public readonly string $kind,
        public readonly string $host,
        public readonly User $actor,
    ) {
    }
}
