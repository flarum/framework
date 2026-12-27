<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Api\Controller;

use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Work\PendingUndo;
use Flarum\ExtensionManager\Work\UpdateCheck;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\ClientInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * What the last check found, for the dashboard's alert.
 *
 * Asked on every visit to the dashboard, so it leaves out the rest of what
 * {@see StateController} works out. Like it, this finishes an undo that still has
 * its database changes to take back: after an update that was put back, the
 * dashboard is where an admin lands first.
 */
class UpdatesController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected ExtensionManager $extensions,
        protected Paths $paths,
        protected RunStore $runs,
        protected ClientInterface $http,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        PendingUndo::finish($this->translator, $this->runs->latest(), $this->paths);

        $check = new UpdateCheck(StorageDir::of($this->paths->storage).'/updates.json', $this->http);
        $cached = $check->current($this->paths->base.'/composer.lock');

        return new JsonResponse([
            'available' => $this->named((array) ($cached['updates'] ?? [])),
            'checkedAt' => $cached['checkedAt'] ?? null,
            'uncheckable' => count((array) ($cached['uncheckable'] ?? [])),
        ]);
    }

    /**
     * @param array<string,array<string,string>> $updates
     * @return list<array{package:string,name:string,from:string|null,to:string|null}>
     */
    protected function named(array $updates): array
    {
        $titles = [];

        foreach ($updates === [] ? [] : $this->extensions->getExtensions() as $extension) {
            $titles[$extension->name] = $extension->getTitle();
        }

        return array_map(fn (string $package): array => [
            'package' => $package,
            'name' => $titles[$package] ?? $package,
            'from' => $updates[$package]['from'] ?? null,
            'to' => $updates[$package]['to'] ?? null,
        ], array_keys($updates));
    }
}
