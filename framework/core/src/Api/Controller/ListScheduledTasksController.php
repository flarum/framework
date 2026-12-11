<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Controller;

use DateTimeZone;
use Flarum\Console\SchedulerManager;
use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ListScheduledTasksController implements RequestHandlerInterface
{
    public function __construct(
        protected SchedulerManager $scheduler
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        return new JsonResponse([
            'data' => $this->scheduler->tasks(),
            'meta' => [
                'timezones' => DateTimeZone::listIdentifiers(),
            ],
        ]);
    }
}
