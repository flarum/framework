<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Controller;

use Flarum\Console\SchedulerManager;
use Flarum\Http\RequestUtil;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class UpdateScheduledTaskController implements RequestHandlerInterface
{
    public function __construct(
        protected SchedulerManager $scheduler
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $parsed = $request->getParsedBody();
        $body = is_array($parsed) ? $parsed : [];
        $id = (string) Arr::get($body, 'id', '');
        $expression = Arr::get($body, 'expression');
        $timezone = Arr::get($body, 'timezone');
        $reset = (bool) Arr::get($body, 'reset', false);

        $this->scheduler->updateTask(
            $id,
            is_string($expression) ? $expression : null,
            is_string($timezone) ? $timezone : null,
            $reset
        );

        return new JsonResponse(['data' => $this->scheduler->tasks()]);
    }
}
