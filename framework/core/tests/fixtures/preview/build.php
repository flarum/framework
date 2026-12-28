<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Extend;
use Flarum\Formatter\Formatter;
use Flarum\Foundation\Config;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use s9e\TextFormatter\Configurator;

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
        return $this->getRenderer()->render($this->getParser()->parse($text));
    }
};

$container = new Container;
$container->instance('flarum.formatter', $formatter);

// Mentions need a database: flarum/mentions tests that their templates are supported.
foreach (['markdown', 'bbcode', 'emoji'] as $extension) {
    foreach (require "$root/extensions/$extension/extend.php" as $extender) {
        if ($extender instanceof Extend\Formatter) {
            $extender->extend($container);
        }
    }
}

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
