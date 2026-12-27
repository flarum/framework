<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\User\User;

/** A credential was added or replaced. It is not part of the event, and neither is its user name, which can be a token too. */
class CredentialSaved
{
    public function __construct(
        public readonly string $kind,
        public readonly string $host,
        public readonly User $actor,
    ) {
    }
}
