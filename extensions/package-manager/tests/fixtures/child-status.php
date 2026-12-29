<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\ExtensionManager\Host\EarlyTranslator;
use Flarum\ExtensionManager\Work\Process;

require is_file(__DIR__.'/../../vendor/autoload.php') ? __DIR__.'/../../vendor/autoload.php' : __DIR__.'/../../../../vendor/autoload.php';

// Reap children before proc_close() can collect their exit status, as on --enable-sigchild.
pcntl_signal(SIGCHLD, SIG_IGN);
$command = [PHP_BINARY, '-r', 'exit((int) $argv[1]);'];
$control = proc_open([...$command, '7'], [], $pipes);
$codes = [proc_close($control)];

foreach (['0', '7'] as $code) {
    $codes[] = Process::run(EarlyTranslator::make(), [...$command, $code], __DIR__)['code'];
}

echo json_encode($codes);
