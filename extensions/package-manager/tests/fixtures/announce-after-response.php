<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

/**
 * A web request, as far as ExtensionManagerServiceProvider can tell. See RunAnnouncerTest.
 *
 *     php announce-after-response.php <storage> boots|fails
 */

use Flarum\ExtensionManager\Event\RunFinished;
use Flarum\ExtensionManager\ExtensionManagerServiceProvider;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Run\RunAnnouncer;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\Foundation\Application;
use Flarum\Foundation\Event\ApplicationBooted;
use Flarum\Foundation\Paths;
use Flarum\Locale\LocaleManager;
use Flarum\Locale\Translator;
use Flarum\Settings\DefaultSettingsRepository;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Settings\UninstalledSettingsRepository;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Collection;
use Psr\Log\NullLogger;

require is_file(__DIR__.'/../../vendor/autoload.php') ? __DIR__.'/../../vendor/autoload.php' : __DIR__.'/../../../../vendor/autoload.php';

[, $dir, $boots] = $argv;

$app = new Application(new Paths(['base' => $dir, 'public' => $dir, 'storage' => $dir, 'vendor' => $dir.'/vendor']));
$events = new Dispatcher($app);
$runs = StorageDir::of($dir).'/runs';

$app->instance(Events::class, $events);
$app->instance(LocaleManager::class, new LocaleManager(new Translator('en')));
$app->instance(SettingsRepositoryInterface::class, new DefaultSettingsRepository(new UninstalledSettingsRepository(), new Collection()));
$app->instance(RunAnnouncer::class, new RunAnnouncer(new RunStore(EnglishTranslator::make(), $runs), $events, new NullLogger()));

$events->listen(RunFinished::class, function (): void {
    echo "RunFinished\n";
});

(new class($app) extends ExtensionManagerServiceProvider {
    public function announceEnds(string $runs): void
    {
        parent::announceEnds($runs);
    }
})->announceEnds($runs);

if ($boots === 'boots') {
    $events->dispatch(new ApplicationBooted());
    echo "response\n";
}
