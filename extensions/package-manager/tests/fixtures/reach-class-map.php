<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

/* argv: <vendorDir>. Whether recovery reaches a class only Composer's class map knows, while its package is away. */
$loader = require is_file(__DIR__.'/../../vendor/autoload.php') ? __DIR__.'/../../vendor/autoload.php' : __DIR__.'/../../../../vendor/autoload.php';

use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Run\Unfinished;

$vendor = $argv[1];
// As Composer's generated map spells it.
$loader->addClassMap(['OnlyInTheClassMap' => $vendor.'/composer/../acme/p20/Resources/stubs/OnlyInTheClassMap.php']);

(new ReflectionMethod(Unfinished::class, 'reachMoved'))->invoke(null, $vendor, Swapping::read($vendor));

echo class_exists('OnlyInTheClassMap') ? 'found' : 'not found';
