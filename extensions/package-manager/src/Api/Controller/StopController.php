<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Api\Controller;

use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Stop a running update between two steps.
 *
 * It ends as a stopped run, which offers Undo like any other: before anything
 * was swapped there is nothing to put back; after, Undo restores the packages.
 * Taken under the run's lock, so it never lands in the middle of a step. Refused
 * while files are being swapped: that lasts seconds, and stopping halfway is
 * exactly the state this release exists to remove.
 */
class StopController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected RunStore $runs,
        protected StepRunner $runner,
        protected Paths $paths,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $run = $this->runs->latest();

        if ($run === null || $run->isFinished()) {
            return new JsonResponse(['run' => $this->runs->present($run)]);
        }

        if (Swapping::runId($this->paths->storage) === $run->id) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.stop_while_swapping'), 'swapping', 409);
        }

        $run = $this->runner->whileHolding($run->id, $this->translator->trans('flarum-extension-manager.api.rollback.busy'), function () use ($run, $actor) {
            $current = $this->runs->load($run->id) ?? $run;

            if ($current->isFinished()) {
                return $current;
            }

            $where = $current->phase.($current->current() !== null ? ' → '.$current->current() : '');
            $stopped = $this->translator->trans('flarum-extension-manager.api.run.stopped_by', ['name' => $actor->display_name]);
            $current = $current->failed($stopped, $where, time(), $this->runner->failedNote($where, $stopped));
            $this->runs->save($current);

            return $current;
        });

        return new JsonResponse(['run' => $this->runs->present($run)]);
    }
}
