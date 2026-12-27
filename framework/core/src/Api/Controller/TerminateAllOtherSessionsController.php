<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Controller;

use Flarum\Http\RememberAccessToken;
use Flarum\Http\RequestUtil;
use Flarum\Http\SessionAccessToken;
use Flarum\User\Event\OtherSessionsTerminated;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Http\Message\ServerRequestInterface;

class TerminateAllOtherSessionsController extends AbstractDeleteController
{
    public function __construct(
        protected Dispatcher $events
    ) {
    }

    protected function delete(ServerRequestInterface $request): void
    {
        $actor = RequestUtil::getActor($request);

        $actor->assertRegistered();

        $current = RequestUtil::getAccessToken($request);

        // Delete all session access tokens except for this one.
        $deleted = $actor
            ->accessTokens()
            ->when($current, fn (Builder $query) => $query->whereKeyNot($current->id))
            ->where(function (Builder $query): void {
                $query
                    ->where('type', SessionAccessToken::$type)
                    ->orWhere('type', RememberAccessToken::$type);
            })->delete();

        if ($deleted > 0) {
            $this->events->dispatch(new OtherSessionsTerminated($actor));
        }
    }
}
