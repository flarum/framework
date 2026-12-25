<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use RuntimeException;

/** A CappedStream reached its limit; see there. */
final class CappedStreamFull extends RuntimeException
{
}
