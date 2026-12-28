<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Extend;
use Flarum\Extension\ExtensionManager;
use Flarum\Formatter\Formatter;
use Flarum\Foundation\Config;
use Flarum\Http\RouteCollection;
use Flarum\Http\RouteCollectionUrlGenerator;
use Flarum\Http\UrlGenerator;
use Flarum\Mentions\ConfigureMentions;
use Flarum\Tags\Tag;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Collection;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Utils;

/*
 * Prints the preview's JavaScript, and what the server's renderer makes of each text on STDIN, for
 * js/tests/integration/forum/formatterPreview.test.js.
 */

$root = __DIR__.'/../../../../..';

require $root.'/vendor/autoload.php';

$cacheDir = sys_get_temp_dir().'/flarum-preview-'.bin2hex(random_bytes(8));
mkdir($cacheDir);
register_shutdown_function(function () use ($cacheDir): void {
    array_map(unlink(...), glob($cacheDir.'/*'));
    rmdir($cacheDir);
});

$formatter = new class(new Repository(new ArrayStore), $cacheDir, new Config(['url' => 'http://localhost'])) extends Formatter {
    /**
     * Without the rendering callbacks, whose changes to a post (rel attributes, discussion titles) the
     * preview doesn't have.
     */
    public function renderTemplates(string $text): string
    {
        $parser = $this->getParser();
        $parser->registeredVars['mentions'] = ['tags' => new Collection([
            (new Tag)->forceFill(['id' => 1, 'name' => 'General', 'slug' => 'general']),
            (new Tag)->forceFill(['id' => 2, 'name' => 'Hindi', 'slug' => 'हिन्दी']),
        ])];

        $renderer = $this->getRenderer();
        $renderer->setParameter('L_WROTE', 'schrieb');

        return $renderer->render(Utils::replaceAttributes($parser->parse($text), 'TAGMENTION', fn (array $attributes): array => [
            ...$attributes,
            'deleted' => false,
            'color' => '#888',
            'icon' => 'fas fa-comment',
            'iconimage' => '',
        ]));
    }
};

$container = new Container;
$container->instance('flarum.formatter', $formatter);

foreach (['markdown', 'bbcode', 'emoji'] as $extension) {
    foreach (require "$root/extensions/$extension/extend.php" as $extender) {
        if ($extender instanceof Extend\Formatter) {
            $extender->extend($container);
        }
    }
}

$url = new class extends UrlGenerator {
    public function __construct()
    {
    }

    public function to(string $collection): RouteCollectionUrlGenerator
    {
        return new RouteCollectionUrlGenerator('http://localhost', (new RouteCollection)
            ->get('/u/{username}', 'user', '')
            ->get('/d/{id}', 'discussion', '')
            ->get('/t/{slug}', 'tag', ''));
    }
};

$extensions = new class extends ExtensionManager {
    public function __construct()
    {
    }

    public function isEnabled(string $extension): bool
    {
        return true;
    }
};

// Only tag mentions: the others need a database.
$formatter->addConfigurationCallback(new ConfigureMentions($url, $extensions));

$unsupported = [];

$formatter->addConfigurationCallback(function (Configurator $configurator) use (&$unsupported): void {
    $configurator->javascript->onUnsupportedTemplate = function (string $tagName) use (&$unsupported): void {
        $unsupported[] = $tagName;
    };
});

$texts = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

echo json_encode([
    'js' => $formatter->getJs(),
    'unsupported' => $unsupported,
    'server' => array_map($formatter->renderTemplates(...), $texts),
], JSON_THROW_ON_ERROR);
