<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Console;

use Illuminate\Console\Command;

/**
 * @mixin Command
 */
trait PrintsKeysForConfig
{
    /**
     * @param array<string, string|list<string>> $config
     */
    protected function printForConfig(array $config): void
    {
        $this->warn('These are secrets: whoever has them can sign members in to every connected application. Keep them out of version control and logs.');
        $this->newLine();

        $this->line("'oauth_provider' => [");

        foreach (array_filter($config, fn (string|array $value): bool => $value !== []) as $name => $value) {
            $value = is_array($value) ? '['.implode(', ', array_map(fn ($key): string => var_export($key, true), $value)).']' : var_export($value, true);

            $this->line("    '$name' => $value,");
        }

        $this->line('],');
    }
}
