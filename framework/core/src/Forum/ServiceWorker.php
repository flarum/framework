<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum;

use Flarum\Forum\Branding\OpenAsApp;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory;
use Psr\Log\LoggerInterface;

class ServiceWorker
{
    protected OpenAsApp $openAsApp;

    public function __construct(
        protected Container $container,
        protected Factory $view,
        protected UrlGenerator $url,
        protected LoggerInterface $logger,
        protected SettingsRepositoryInterface $settings,
        ?OpenAsApp $openAsApp = null
    ) {
        $this->openAsApp = $openAsApp ?? resolve(OpenAsApp::class);
    }

    public function enabled(): bool
    {
        return $this->openAsApp->enabled() || $this->container->make('flarum.forum.service_worker') !== [];
    }

    public function script(): string
    {
        if (! $this->enabled()) {
            return (string) file_get_contents(__DIR__.'/../../js/serviceWorker/unregister.js');
        }

        $options = [
            'url' => $this->offlinePath(),
            'version' => substr(md5($this->offlinePage()), 0, 8),
            'skip' => $this->skippedPaths(),
        ];

        $script = file_get_contents(__DIR__.'/../../js/serviceWorker/offlinePage.js')
            .'offlinePage('.json_encode($options, JSON_UNESCAPED_SLASHES).");\n";

        // Each script is a file of its own, so one that doesn't parse throws
        // here, where it's caught, rather than stopping the whole worker.
        foreach ($this->parts() as $key => $part) {
            $url = (string) parse_url($this->url->to('forum')->route('serviceWorker.part', ['part' => $key]), PHP_URL_PATH);

            $script .= "\n// ".($part['owner'] ?? 'Added without an extension')."\n";
            $script .= "try {\n  importScripts(".json_encode($url.'?v='.substr(md5_file($part['file']), 0, 8), JSON_UNESCAPED_SLASHES).");\n"
                ."} catch (error) {\n  console.error(error);\n}\n";
        }

        return $script;
    }

    /**
     * An extension's script, in a function of its own.
     */
    public function part(string $key): ?string
    {
        $part = $this->parts()[$key] ?? null;

        if ($part === null) {
            return null;
        }

        return "(function () {\n".file_get_contents($part['file'])."\n})();\n";
    }

    /**
     * @return array<string, array{file: string, owner: string|null}> key, like "acme-push-0" => script
     */
    protected function parts(): array
    {
        $parts = [];
        $counts = [];

        foreach ($this->container->make('flarum.forum.service_worker') as $part) {
            // From who added it and in what order, not from where the file
            // is, so every server behind a load balancer agrees on the key.
            $owner = $part['owner'] ?? 'site';
            $key = $owner.'-'.($counts[$owner] = ($counts[$owner] ?? -1) + 1);

            if (! is_file($part['file'])) {
                $this->logger->warning("Service worker script {$part['file']} does not exist.");

                continue;
            }

            $parts[$key] = $part;
        }

        return $parts;
    }

    public function offlinePage(): string
    {
        return $this->view->make('flarum.forum::offline')
            ->with('retryUrl', $this->offlinePath())
            ->render();
    }

    /**
     * Where the admin frontend and the API live, from the paths in config.php.
     * Their pages load from the network as if there were no worker.
     *
     * @return list<string>
     */
    protected function skippedPaths(): array
    {
        $paths = array_map(
            fn (string $frontend): string => rtrim((string) parse_url($this->url->to($frontend)->base(), PHP_URL_PATH), '/'),
            ['admin', 'api']
        );

        return array_values(array_unique(array_filter($paths)));
    }

    protected function offlinePath(): string
    {
        return (string) parse_url($this->url->to('forum')->route('offline'), PHP_URL_PATH);
    }
}
