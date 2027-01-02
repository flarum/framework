<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Api\Controller;

use Flarum\ExtensionManager\Event\CopiesPruned;
use Flarum\ExtensionManager\Event\RetentionChanged;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Prune\Pruner;
use Flarum\ExtensionManager\Prune\Retention;
use Flarum\Foundation\Paths;
use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The rollback copies: how much room they take, what a prune would free, and
 * the button that does it.
 *
 * GET is a dry run and nothing else. It is what the screen's confirm quotes,
 * so the number somebody agrees to is the number the same rule just computed —
 * and the POST recomputes it rather than trusting a list the browser sends
 * back. The browser asks WHETHER to prune, never WHAT.
 *
 * Not part of /extension-manager/state on purpose: that is polled every couple of
 * seconds during an update, and sizing the trash walks every file in it.
 */
class TrashController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
        protected Dispatcher $events,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $dir = StorageDir::of($this->paths->storage);
        $retention = new Retention($dir);
        $pruner = new Pruner($this->translator, $dir, $retention);
        $pruned = null;

        if ($request->getMethod() === 'POST') {
            $body = (array) $request->getParsedBody();

            match ((string) Arr::get($body, 'action', '')) {
                'prune' => $pruned = $this->prune($pruner, $actor),
                'settings' => $this->save($retention, $body, $actor),
                default => throw new ValidationException(['action' => $this->translator->trans('flarum-extension-manager.api.unknown_action')]),
            };
        }

        $plan = $pruner->plan(true);

        $keptTrash = array_values(array_filter($plan['keep'], fn (array $r): bool => $r['kind'] === 'trash'));

        return new JsonResponse([
            'settings' => $plan['settings'],
            'trashBytes' => $plan['trashBytes'],
            'trashFiles' => $plan['trashFiles'],
            'trashCount' => count($keptTrash) + count(array_filter($plan['remove'], fn (array $r): bool => $r['kind'] === 'trash')),
            'keptCount' => count($keptTrash),
            'removeCount' => count($plan['remove']),
            'removeBytes' => $plan['removeBytes'],
            'removeFiles' => $plan['removeFiles'],
            'remove' => array_map(fn (array $r): array => [
                'kind' => $r['kind'], 'name' => $r['name'], 'bytes' => $r['bytes'], 'why' => $r['why'],
            ], $plan['remove']),
            'lastPrune' => $retention->lastPrune(),
            'pruned' => $pruned,
        ]);
    }

    /** @return array<string,mixed> */
    protected function prune(Pruner $pruner, User $actor): array
    {
        $pruned = $pruner->prune('admin');

        if ($pruned['removed'] > 0) {
            $this->events->dispatch(new CopiesPruned($pruned['removed'], $pruned['freed'], $actor));
        }

        return $pruned;
    }

    /** @param array<string,mixed> $body */
    protected function save(Retention $retention, array $body, User $actor): void
    {
        $before = $retention->settings();
        $retention->save(Arr::get($body, 'keepDays'), Arr::get($body, 'keepRuns'));
        $now = $retention->settings();

        if ($now !== $before) {
            $this->events->dispatch(new RetentionChanged($now['keepDays'], $now['keepRuns'], $actor));
        }
    }
}
