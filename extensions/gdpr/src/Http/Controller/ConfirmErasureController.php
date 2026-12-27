<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Http\Controller;

use Carbon\Carbon;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\Events\ErasureConfirmed;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Http\RequestUtil;
use Flarum\Http\SessionAuthenticator;
use Flarum\Http\UrlGenerator;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;

class ConfirmErasureController implements RequestHandlerInterface
{
    public function __construct(protected UrlGenerator $url, protected SessionAuthenticator $authenticator, protected Dispatcher $events)
    {
    }

    public function handle(Request $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $token = Arr::get($request->getQueryParams(), 'token');

        /** @var ErasureRequest $erasureRequest */
        $erasureRequest = ErasureRequest::query()
            ->with('user')
            ->where('verification_token', $token)
            ->firstOrFail();

        /**
         * @TODO: the token is enough to confirm the erasure request. We should not require the user to be logged in.
         */
        if ($erasureRequest->user->isNot($actor) && ! $actor->isGuest()) {
            throw new ValidationException(['user' => 'Erase requests cannot be confirmed by different users.']);
        }

        if (in_array($erasureRequest->status, [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_PROCESSED, ErasureRequest::STATUS_MANUAL])) {
            throw new ValidationException(['request' => 'This erasure request has already been processed.']);
        }

        $ip = $request->getAttribute('ipAddress');

        $updated = ErasureRequest::query()
            ->whereKey($erasureRequest->id)
            ->where('status', ErasureRequest::STATUS_AWAITING_USER_CONFIRMATION)
            ->update([
                'user_confirmed_at' => Carbon::now(),
                'status' => ErasureRequest::STATUS_USER_CONFIRMED,
                'cancelled_at' => null,
                'verification_token' => null,
                'confirmation_ip' => $ip,
                'auto_attempts' => 0,
                'processing_started_at' => null,
                'previous_state' => null,
            ]);

        if ($updated === 0) {
            throw new ValidationException(['request' => 'This erasure request has already been processed.']);
        }

        $erasureRequest->refresh();

        // Attribute to the request's owner: confirmation may arrive via the
        // emailed token while logged out, so $actor can be a guest.
        $this->events->dispatch(new ErasureConfirmed($erasureRequest->user, $erasureRequest));

        return new RedirectResponse($this->url->to('forum')->base().'?erasureRequestConfirmed=1');
    }
}
