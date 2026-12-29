<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

class Subprocess extends Process
{
    protected function isSigchildEnabled(): bool
    {
        if (DIRECTORY_SEPARATOR !== '/' || function_exists('phpinfo')) {
            return parent::isSigchildEnabled();
        }

        // Without phpinfo, prefer Symfony's status pipe unless the host lacks its shell.
        // open_basedir can hide both paths from PHP while proc_open can still use them.
        return ini_get('open_basedir') || (is_executable('/bin/sh') && is_writable('/dev/null'));
    }

    /** @param (callable(string, string): void)|null $callback */
    public function runForStatus(?callable $callback = null): int
    {
        try {
            return $this->run($callback);
        } catch (ProcessSignaledException) {
            // A killed command can still have useful diagnostics on stderr.
            return $this->getExitCode() ?? -1;
        }
    }
}
