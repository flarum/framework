<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

/*
 * The guard as a web request runs it after a swap was killed while symfony/translation
 * was out of vendor/: Composer's map points it at the absent package.
 * Only Composer itself is faked (the test tree is not a Composer project).
 *
 * argv: <vendorDir>. Prints what Unfinished::respond() answered.
 */
$loader = require is_file(__DIR__.'/../../vendor/autoload.php') ? __DIR__.'/../../vendor/autoload.php' : __DIR__.'/../../../../vendor/autoload.php';

use Flarum\ExtensionManager\Host\EarlyTranslator;
use Flarum\ExtensionManager\Run\Unfinished;
use Flarum\ExtensionManager\Work\ComposerRunner;

$vendor = $argv[1];
$loader->setPsr4('Flarum\\', [$vendor.'/flarum/core/src']);
$loader->setPsr4('Symfony\\Component\\Translation\\', [$vendor.'/symfony/translation']);

echo Unfinished::respond($vendor, [], fn (array $marker): object => new class(EarlyTranslator::make(), $vendor, $marker['storage'], $marker['run']) extends Unfinished {
    protected function composer(string $base): ComposerRunner
    {
        return new class($this->translator, $base) extends ComposerRunner {
            public function inProcess(): bool
            {
                return false;
            }

            public function run(array $args, int $timeout = 600): array
            {
                return ['code' => 0, 'output' => 'Nothing to install, update or remove'];
            }
        };
    }
});
