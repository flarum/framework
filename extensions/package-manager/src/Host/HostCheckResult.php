<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Host;

/** What a HostCheck found, in words for the admin: $what it is, and $why it matters. Both already translated. */
class HostCheckResult
{
    protected function __construct(
        public readonly string $what,
        public readonly string $why,
        public readonly bool $warn = false,
        public readonly bool $refuses = false,
    ) {
    }

    public static function ok(string $what, string $why): self
    {
        return new self($what, $why);
    }

    /** Updates can still be started. */
    public static function warning(string $what, string $why): self
    {
        return new self($what, $why, warn: true);
    }

    /** Shown as a problem, and nothing can be installed, updated or removed: the admin who tries is told $why. */
    public static function refuse(string $what, string $why): self
    {
        return new self($what, $why, refuses: true);
    }
}
