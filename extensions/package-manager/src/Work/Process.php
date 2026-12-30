<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\Locale\TranslatorInterface;
use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

class Process
{
    /**
     * @param list<string> $command
     * @param array<string,string> $env
     * @return array{code:int, output:string}
     */
    public static function run(TranslatorInterface $translator, array $command, string $cwd, array $env = [], int $timeout = 600): array
    {
        if ($env !== []) {
            // Symfony inherits unlisted variables. Composer gets only its explicit environment.
            $env += array_fill_keys(array_keys(getenv() + $_ENV), false);
        }

        $output = '';

        try {
            $process = new Subprocess($command, $cwd, $env, timeout: $timeout);
            $process->disableOutput();
            $code = $process->runForStatus(static function (string $type, string $chunk) use (&$output): void {
                $output .= $chunk;
            });
        } catch (ProcessTimedOutException $e) {
            throw new RuntimeException($translator->trans('flarum-extension-manager.api.process.timeout', [
                'command' => $command[0] ?? $translator->trans('flarum-extension-manager.api.process.the_command_start'),
                'seconds' => (string) $timeout,
            ]), previous: $e);
        } catch (ExceptionInterface $e) {
            throw new RuntimeException($translator->trans('flarum-extension-manager.api.process.start_failed', [
                'command' => $command[0] ?? $translator->trans('flarum-extension-manager.api.process.the_command'),
            ]), previous: $e);
        }

        return ['code' => $code, 'output' => trim($output)];
    }
}
