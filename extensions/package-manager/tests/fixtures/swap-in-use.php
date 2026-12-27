<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

/*
 * argv: <vendorDir> <storage> <run> <finish|fail|recover|recover-back|undo>. Prints the version each class was
 * loaded from: during Composer's run, during the bridge, then afterwards.
 */
$loader = require is_file(__DIR__.'/../../vendor/autoload.php') ? __DIR__.'/../../vendor/autoload.php' : __DIR__.'/../../../../vendor/autoload.php';

use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\Reverted;
use Flarum\ExtensionManager\Run\Unfinished;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;

[, $vendor, $storage, $run, $mode] = $argv;
$loader->setPsr4('Acme\\Used\\', [$vendor.'/acme/used/src', $vendor.'/acme/used/legacy']);
$loader->setPsr4('Acme\\Unused\\', [$vendor.'/acme/unused/src']);
$loader->setPsr4('Acme\\Shared\\', [$vendor.'/acme/used/shared', $vendor.'/acme/unused/shared', $vendor.'/acme/removed/shared', $vendor.'/acme/added/shared']);
$loader->addClassMap(['Acme\\Used\\Mapped' => $vendor.'/composer/../acme/used/'.($mode === 'undo' ? 'src' : 'classes').'/Mapped.php']);
$loader->set('Acme_Zero_', [$vendor.'/acme/unused/lib']);
$GLOBALS['seen'] = [];

// As Unfinished::respond() does before it settles a run; the swapping request has the package loaded instead.
str_starts_with($mode, 'recover') ? Unfinished::reachMoved($vendor, (array) Swapping::read($vendor)) : class_exists('Acme\\Used\\Before');

$translator = EnglishTranslator::make();
$composer = new class($translator, dirname($vendor)) extends ComposerRunner {
    public function inProcess(): bool
    {
        return true;
    }

    public function run(array $args, int $timeout = 600): array
    {
        $GLOBALS['seen']['composer'] ??= Acme\Used\Composer::VERSION;

        return ['code' => 0, 'output' => 'Nothing to install, update or remove'];
    }
};

$plan = array_map(fn (array $row): Change => Change::fromArray($row), json_decode((string) file_get_contents($storage.'/extension-manager/runs/'.$run.'/plan.json'), true)['changes']);
$bridge = function () use ($mode): string {
    $GLOBALS['seen']['bridge'] = Acme\Used\Bridge::VERSION.' added:'.Acme\Added\Bridge::VERSION;

    return $mode === 'fail' ? throw new RuntimeException('the bridge failed') : '';
};

SwapFinisher::preload();

try {
    $finisher = SwapFinisher::for($translator, dirname($vendor), $vendor, $storage, $run, $composer, fn (): null => null);
    in_array($mode, ['undo', 'recover-back'], true) ? $finisher->putBack('undone') : $finisher->finishOrPutBack($plan, $bridge);
} catch (Reverted) {
}

echo implode(' ', [...$GLOBALS['seen'], Acme\Used\Moved::VERSION, Acme\Unused\After::VERSION, Acme\Shared\Moved::VERSION, Acme\Used\Mapped::VERSION, Acme_Zero_Thing::VERSION, Acme\Removed\After::VERSION, Acme\Shared\Split::VERSION]);
