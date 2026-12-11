<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

/**
 * Thrown where a test expects an exception and the code under test returned
 * instead. Not $this->fail(): PHPUnit's failure is a RuntimeException, so a
 * `catch (RuntimeException)` around the call would swallow it and the test
 * would pass. This is a LogicException, which none of those catches take.
 */
final class Unreached extends \LogicException
{
}
