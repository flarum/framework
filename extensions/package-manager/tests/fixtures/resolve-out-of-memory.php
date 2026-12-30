<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

/*
 * An in-process resolve that runs out of memory, for ResolverTest: a fatal error
 * can only be watched from another process.
 *
 * Usage: php resolve-out-of-memory.php <project> <work>
 */

use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\PinnedRequirements;
use Flarum\ExtensionManager\Work\PlanFile;
use Flarum\ExtensionManager\Work\Resolver;

require dirname(__DIR__, 4).'/vendor/autoload.php';

[, $project, $work] = $argv;

$translator = EnglishTranslator::make();

$composer = new class($translator, $project, __FILE__, $project.'/home') extends ComposerRunner {
    /** @var list<string> kept by an object that outlives the call: PHP frees a local once the call is abandoned */
    protected array $hoard = [];

    public function inProcess(): bool
    {
        return true;
    }

    public function run(array $args, int $timeout = 600): array
    {
        file_put_contents($this->installPath.'/composer.json', '{"half":"edited"}');
        file_put_contents($this->installPath.'/composer.lock', '{"half":"written"}');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024));

        while (true) {
            $this->hoard[] = str_repeat('x', 1000).count($this->hoard);
        }
    }
};

$pins = new PinnedRequirements($translator, $project.'/composer.json', ['acme/widget']);

(new Resolver($translator, $project, $work, $composer, new PlanFile($translator, $work), $pins, ['acme/widget'], 'update'))->resolve();
