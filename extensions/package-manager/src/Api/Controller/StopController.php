<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Api\Controller;

use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Run\Stopping;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Stop the update the admin confirmed, before any file has moved (Stopping).
 * While a step holds the run's lock the stop is left for the next step.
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

        $confirmed = (string) (((array) $request->getParsedBody())['run'] ?? '');
        $run = $this->runs->latest();

        if ($run === null || $run->id !== $confirmed || $run->isFinished()) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.stop_gone'), 'run_gone', 409);
        }

        if (! Stopping::allowed($run)) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.stop_too_late'), 'stop_too_late', 409);
        }

        $name = (string) $actor->display_name;

        try {
            $run = $this->runner->whileHolding($run->id, '', function () use ($run, $name, $actor): Run {
                $current = $this->runs->load($run->id) ?? $run;

                if (! Stopping::allowed($current)) {
                    throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.stop_too_late'), 'stop_too_late', 409);
                }

                return Stopping::stop($this->translator, $this->runs, $current, $name, $this->paths->base, $actor->id);
            });
        } catch (RefusedException $busy) {
            if ($busy->getType() !== 'run_in_progress') {
                throw $busy;
            }

            try {
                $requested = Stopping::request($this->runs->dir(), $run->id, $name, $this->paths->base, $actor->id);
            } catch (\RuntimeException $e) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $e->getMessage()]), 'stop_unwritable', 500);
            }

            if (! $requested) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.stop_too_late_started'), 'stop_too_late', 409);
            }

            return new JsonResponse(['run' => $this->runs->present($run), 'stopping' => true], 202);
        }

        return new JsonResponse(['run' => $this->runs->present($run)]);
    }
}
