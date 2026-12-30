<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\User\User;

/** The command-line PHP that updates run with; null when it is looked for again. */
class PhpPathChanged
{
    public function __construct(
        public readonly ?string $path,
        public readonly User $actor,
    ) {
    }
}
