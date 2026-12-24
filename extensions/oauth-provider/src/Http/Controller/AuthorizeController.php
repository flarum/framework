<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Http\Controller;

use Carbon\Carbon;
use Flarum\Http\AccessToken;
use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Flarum\OAuthProvider\Access\MemberAccess;
use Flarum\OAuthProvider\ClientRegistration\ClientMetadataException;
use Flarum\OAuthProvider\ClientRegistration\MetadataDocumentClients;
use Flarum\OAuthProvider\Event\AuthorizationWithdrawn;
use Flarum\OAuthProvider\Event\Authorized;
use Flarum\OAuthProvider\Models\AuthCode;
use Flarum\OAuthProvider\Models\Client;
use Flarum\OAuthProvider\Models\Consent;
use Flarum\OAuthProvider\Scope\ScopeRegistry;
use Flarum\OAuthProvider\Server\AuthorizationServerFactory;
use Flarum\OAuthProvider\Server\AuthorizationServerMetadata;
use Flarum\OAuthProvider\Server\Entity\UserEntity;
use Flarum\OAuthProvider\Server\RequestType\AuthorizationRequest as ResourceAuthorizationRequest;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\UniqueConstraintViolationException;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;

class AuthorizeController implements RequestHandlerInterface
{
    /** Session key: re-authentication tickets mapped to the login they were issued under. */
    protected const string REAUTH_TICKETS = 'flarum-oauth-provider.reauth_tickets';

    /** Hidden form field binding a consent screen to the redirect target it showed. */
    public const string CONSENT_TOKEN_PARAM = 'oauth_consent_token';

    /** Query parameter carrying a request's re-authentication ticket back from the login form. */
    public const string REAUTH_TICKET_PARAM = 'oauth_reauth_ticket';

    /** Seconds a re-authentication ticket stays valid. */
    protected const int REAUTH_TICKET_LIFETIME = 600;

    public function __construct(
        protected AuthorizationServerFactory $factory,
        protected Factory $view,
        protected UrlGenerator $url,
        protected ScopeRegistry $scopes,
        protected MetadataDocumentClients $metadataDocuments,
        protected AuthorizationServerMetadata $metadata,
        protected MemberAccess $access,
        protected Dispatcher $events,
    ) {
    }

    public function handle(Request $request): ResponseInterface
    {
        // The consent screen must never be framed (clickjacking); the headers
        // go on every response so no branch can forget them.
        return $this->authorize($request)
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'");
    }

    protected function authorize(Request $request): ResponseInterface
    {
        $clientId = $request->getQueryParams()['client_id'] ?? null;

        if (is_string($clientId)) {
            try {
                $this->metadataDocuments->resolve($clientId, (string) $request->getAttribute('ipAddress'));
            } catch (ClientMetadataException $e) {
                return new JsonResponse(['error' => $e->error, 'error_description' => $e->getMessage()], 400);
            }
        }

        $server = $this->factory->authorizationServer();

        try {
            $authRequest = $server->validateAuthorizationRequest($request);
        } catch (OAuthServerException $exception) {
            if ($exception->hasRedirect()) {
                /** @var Client|null $client */
                $client = is_string($clientId) ? Client::query()->find($clientId) : null;

                if (! $this->trustsRedirect($client, RequestUtil::getActor($request), array_values((array) $client?->redirect_uris))) {
                    return $this->untrustedRedirectError($client, $client?->name, Client::hostOf((string) $exception->getRedirectUri()), $exception->getErrorType());
                }
            }

            return $this->withIssuer($exception->generateHttpResponse(new \Laminas\Diactoros\Response()));
        }

        $actor = RequestUtil::getActor($request);
        $queryParams = $request->getQueryParams();
        $prompt = $queryParams['prompt'] ?? null;
        $nonce = $queryParams['nonce'] ?? null;
        $maxAge = isset($queryParams['max_age']) ? (int) $queryParams['max_age'] : null;
        $prompts = is_string($prompt) ? preg_split('/\s+/', trim($prompt), -1, PREG_SPLIT_NO_EMPTY) : [];
        $promptNone = in_array('none', $prompts, true);

        $authTime = $this->sessionAuthTime($request);

        // OIDC max_age: if the user's session is older than max_age seconds (or
        // we can't determine when they last authenticated), force re-auth even
        // if they're currently logged in. prompt=login has the same effect.
        /** @var Session|null $session */
        $session = $request->getAttribute('session');
        $ticket = $queryParams[self::REAUTH_TICKET_PARAM] ?? null;
        $ticket = is_string($ticket) ? $ticket : null;

        $forcesReAuth = in_array('login', $prompts, true)
            || ($maxAge !== null && ($authTime === null || (Carbon::now()->getTimestamp() - $authTime->getTimestamp()) >= $maxAge));
        $needsReAuth = $actor->isGuest() || $forcesReAuth;

        // Re-authentication this very request asked for is satisfied once the
        // user has signed in again; without this, prompt=login and max_age=0
        // would ask forever.
        if ($needsReAuth && ! $actor->isGuest() && $this->reAuthSatisfied($session, $ticket)) {
            $needsReAuth = false;
        }

        if ($needsReAuth) {
            if ($promptNone) {
                return $this->errorBeforeConsent($authRequest, $actor, 'login_required', 'The user needs to authenticate.');
            }

            $base = $this->url->to('forum')->base();
            $returnQuery = $request->getUri()->getQuery();

            // A request that demands a fresh login returns with a ticket tying
            // the next login to it, so it neither satisfies nor is satisfied by
            // another. A guest has no login yet, so any login satisfies theirs.
            if ($forcesReAuth && $session !== null) {
                $returnQuery = $this->withQueryParam($returnQuery, self::REAUTH_TICKET_PARAM, $this->reAuthTicket($session, $ticket));
            } elseif (! $actor->isGuest()) {
                return $this->errorBeforeConsent($authRequest, $actor, 'login_required', 'The user needs to authenticate.');
            }

            $returnTo = urlencode($this->forumUrl($request, $returnQuery));

            // A signed-in user must be shown the login form anyway.
            $reAuth = $actor->isGuest() ? '' : '&oauth_reauth=1';

            return new RedirectResponse($base.'/?oauth_login=1'.$reAuth.'&return_to='.$returnTo);
        }

        // Suspended and anonymised members, among others, may not connect.
        if (! $this->access->allows($actor)) {
            $this->forgetReAuthTicket($session, $ticket);

            return $this->errorBeforeConsent($authRequest, $actor, 'access_denied', 'This account may not connect applications.');
        }

        $clientId = $authRequest->getClient()->getIdentifier();
        $redirectUris = array_values((array) $authRequest->getClient()->getRedirectUri());
        $requestedScopes = array_map(fn ($scope) => $scope->getIdentifier(), $authRequest->getScopes());

        $params = $request->getParsedBody() ?? [];
        $method = strtoupper($request->getMethod());

        // A decision is honoured only while its binding token matches the
        // redirect target in force; on a mismatch $redirectChanged redraws the
        // screen below with no shortcut, so a stale Cancel can't grant either.
        $redirectChanged = false;

        if ($method === 'POST' && isset($params['oauth_consent_approved'])) {
            if ($this->consentBindingMatches($session, $params[self::CONSENT_TOKEN_PARAM] ?? null, $clientId, $redirectUris)) {
                $approved = $params['oauth_consent_approved'] === '1';
                $createdConsentId = $approved ? $this->rememberConsent((int) $actor->id, $clientId, $requestedScopes, $redirectUris) : null;

                $this->forgetReAuthTicket($session, $ticket);

                return $this->completeAuthorization($authRequest, $server, $actor, $session, $approved, $nonce, $authTime, consented: $approved, createdConsentId: $createdConsentId);
            }

            $redirectChanged = true;
        }

        // Previously-granted consent still covers this request — skip the prompt
        // unless the client explicitly asked for re-consent via prompt=consent.
        if (! $redirectChanged && ! in_array('consent', $prompts, true) && $this->hasExistingConsent((int) $actor->id, $clientId, $requestedScopes, $redirectUris)) {
            $this->forgetReAuthTicket($session, $ticket);

            return $this->completeAuthorization($authRequest, $server, $actor, $session, true, $nonce, $authTime, consented: false);
        }

        if (! $redirectChanged && $promptNone) {
            $this->forgetReAuthTicket($session, $ticket);

            return $this->errorBeforeConsent($authRequest, $actor, 'interaction_required', 'The user needs to grant consent.');
        }

        $scopeDescriptions = [];

        foreach ($authRequest->getScopes() as $scope) {
            $scopeDescriptions[$scope->getIdentifier()] = $this->scopes->description($scope->getIdentifier()) ?? $scope->getIdentifier();
        }

        $csrfToken = $request->getAttribute('session')?->token();

        $consentToken = $this->consentBindingToken($session, $clientId, $redirectUris);

        /** @var Client|null $clientModel */
        $clientModel = Client::query()->find($clientId);

        // Self-described clients (metadata document, dynamic registration)
        // choose their own name, so they are marked unverified and the user
        // is shown where they would be sent back to.
        $selfDescribed = $clientModel !== null && $clientModel->source !== Client::SOURCE_ADMIN;
        $destinationHost = $this->redirectHost($authRequest);
        // The standing "you'll be sent to" line is for self-described clients;
        // the changed-details notice names the destination for any client.
        $redirectHost = $selfDescribed ? $destinationHost : null;

        // Only a host the server has checked names the client: the metadata
        // document's own URL. A self-registered client's client_uri is its own
        // claim, so it is named only by the redirect host shown below.
        $sourceHost = $clientModel?->source === Client::SOURCE_METADATA_DOCUMENT
            ? $clientModel->sourceHost()
            : null;

        $html = $this->view->make('flarum-oauth-provider::consent', [
            'client' => $authRequest->getClient(),
            'unverified' => $selfDescribed,
            'sourceHost' => $sourceHost,
            'redirectHost' => $redirectHost,
            'scopes' => $scopeDescriptions,
            'actor' => $actor,
            'actorClass' => RequestUtil::getActorHtmlClass($request),
            'formAction' => $this->forumUrl($request, $request->getUri()->getQuery()),
            'csrfToken' => $csrfToken,
            'consentToken' => $consentToken,
            // The redirect target changed while the previous screen was open;
            // warn so a reflexive second approval isn't taken for granted.
            'redirectChanged' => $redirectChanged,
            'destinationHost' => $destinationHost,
        ])->render();

        return new HtmlResponse($html);
    }

    /**
     * @param bool $consented Whether the member approved the client just now,
     *                        rather than an earlier approval covering it.
     * @param int|null $createdConsentId The consent row recording that approval
     *                        created, if it did not merge into an existing one.
     */
    protected function completeAuthorization(
        AuthorizationRequest $authRequest,
        AuthorizationServer $server,
        User $actor,
        ?Session $session,
        bool $approved,
        ?string $nonce = null,
        ?Carbon $authTime = null,
        bool $consented = false,
        ?int $createdConsentId = null,
    ): ResponseInterface {
        $userEntity = new UserEntity();
        $userEntity->setIdentifier((string) $actor->id);

        $authRequest->setUser($userEntity);
        $authRequest->setAuthorizationApproved($approved);

        if ($authRequest instanceof ResourceAuthorizationRequest) {
            $authRequest->setNonce($nonce);
            $authRequest->setAuthTime(($authTime ?? Carbon::now())->toDateTimeImmutable());
        }

        try {
            $response = $this->withIssuer($server->completeAuthorizationRequest($authRequest, new \Laminas\Diactoros\Response()));
        } catch (OAuthServerException $exception) {
            return $this->withIssuer($exception->generateHttpResponse(new \Laminas\Diactoros\Response()));
        }

        // Checked only now that the code (and any consent) is stored, since a
        // disconnect may be running alongside:
        // - Every disconnect revokes codes again after deleting the consent, so
        //   a consent still here means this code will be revoked with the rest
        //   (Consent::revoke()).
        // - A password change or logout everywhere also ends the session first,
        //   which catches a consent this request wrote after it was deleted.
        // Both rely on the disconnect not running inside a database transaction.
        if ($approved) {
            [$error, $description] = match (true) {
                $this->sessionEnded($session, $actor) => ['login_required', 'The session ended before the application was authorized.'],
                ! $this->stillConsented($actor, $authRequest) => ['access_denied', 'The application was disconnected while it was being authorized.'],
                default => [null, null],
            };

            if ($error !== null) {
                $this->withdrawAuthorization($authRequest, $createdConsentId);

                // An approval merged into a consent that is still there stays
                // on record, though no code was handed out for it. (A consent
                // this request created was withdrawn just now.)
                $approvalKept = $consented && $this->stillConsented($actor, $authRequest);
                /** @var Client|null $client */
                $client = Client::query()->find($authRequest->getClient()->getIdentifier());

                if ($client !== null) {
                    $this->events->dispatch(new AuthorizationWithdrawn($actor, $client, $approvalKept));
                }

                return $this->authorizationError($authRequest, $error, $description);
            }
        }

        /** @var Client|null $client */
        $client = $approved ? Client::query()->find($authRequest->getClient()->getIdentifier()) : null;

        if ($client !== null) {
            $this->events->dispatch(new Authorized($actor, $client, $consented));
        }

        return $response;
    }

    /**
     * Not the request URI as received: behind a TLS-terminating proxy it may be
     * http://, and the base path of a subfolder install has been stripped from it.
     */
    protected function forumUrl(Request $request, string $query): string
    {
        $url = $this->url->to('forum')->base().$request->getUri()->getPath();

        return $query === '' ? $url : $url.'?'.$query;
    }

    protected function redirectHost(AuthorizationRequest $authRequest): ?string
    {
        $redirectUri = $authRequest->getRedirectUri() ?? (array) $authRequest->getClient()->getRedirectUri();
        $redirectUri = is_array($redirectUri) ? (string) reset($redirectUri) : $redirectUri;

        return Client::hostOf($redirectUri);
    }

    /**
     * A self-described client's redirect URI is its own claim, so errors go
     * back to it only once the member has approved the client (RFC 9700 §4.11.2).
     */
    protected function errorBeforeConsent(AuthorizationRequest $authRequest, User $actor, string $error, string $description): ResponseInterface
    {
        /** @var Client|null $client */
        $client = Client::query()->find($authRequest->getClient()->getIdentifier());
        $validatedUris = array_values((array) $authRequest->getClient()->getRedirectUri());

        if (! $this->trustsRedirect($client, $actor, $validatedUris)) {
            return $this->untrustedRedirectError($client, $authRequest->getClient()->getName(), $this->redirectHost($authRequest), $error);
        }

        return $this->authorizationError($authRequest, $error, $description);
    }

    /**
     * @param list<string> $redirectUris The redirect URIs the request was validated against.
     */
    protected function trustsRedirect(?Client $client, User $actor, array $redirectUris): bool
    {
        // Gone since the request was validated: nothing vouches for its URIs.
        if ($client === null) {
            return false;
        }

        if ($client->source === Client::SOURCE_ADMIN) {
            return true;
        }

        return ! $actor->isGuest()
            && (bool) $this->activeConsent((int) $actor->id, $client->id)?->coversRedirectUris($redirectUris);
    }

    protected function untrustedRedirectError(?Client $client, ?string $clientName, ?string $redirectHost, string $error): ResponseInterface
    {
        $html = $this->view->make('flarum-oauth-provider::error', [
            'clientName' => $clientName,
            'unverified' => $client !== null && $client->source !== Client::SOURCE_ADMIN,
            'redirectHost' => $redirectHost,
            'error' => $error,
        ])->render();

        return new HtmlResponse($html, 400);
    }

    protected function activeConsent(int $userId, string $clientId): ?Consent
    {
        /** @var Consent|null */
        return Consent::query()
            ->where('user_id', $userId)
            ->where('client_id', $clientId)
            ->where('revoked', false)
            ->first();
    }

    /**
     * Returns an OIDC interaction error to a previously validated redirect URI.
     */
    protected function authorizationError(AuthorizationRequest $authRequest, string $error, string $description): ResponseInterface
    {
        $redirectUri = $authRequest->getRedirectUri() ?? (array) $authRequest->getClient()->getRedirectUri();
        $redirectUri = is_array($redirectUri) ? (string) reset($redirectUri) : $redirectUri;
        $params = ['error' => $error, 'error_description' => $description];

        if ($authRequest->getState() !== null) {
            $params['state'] = $authRequest->getState();
        }

        return $this->withIssuer(new RedirectResponse($redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query($params)));
    }

    /**
     * Adds the RFC 9207 `iss` parameter to a redirect back to the client.
     */
    protected function withIssuer(ResponseInterface $response): ResponseInterface
    {
        $location = $response->getHeaderLine('Location');

        if ($location === '') {
            return $response;
        }

        $separator = str_contains($location, '?') ? '&' : '?';

        return $response->withHeader('Location', $location.$separator.http_build_query(['iss' => $this->metadata->issuer()]));
    }

    /**
     * Whether the session this request signed in with has ended since:
     * logging out, here or everywhere, and changing the password delete its
     * access token. A member signed in some other way, by an extension's own
     * authentication, has no core session to end.
     */
    protected function sessionEnded(?Session $session, User $actor): bool
    {
        $tokenValue = $session?->get('access_token');

        if (! is_string($tokenValue) || $tokenValue === '') {
            return false;
        }

        return ! AccessToken::query()->where('token', $tokenValue)->where('user_id', $actor->id)->exists();
    }

    /**
     * Whether a consent of the member still covers what the request asked for.
     */
    protected function stillConsented(User $actor, AuthorizationRequest $authRequest): bool
    {
        $consent = $this->activeConsent((int) $actor->id, $authRequest->getClient()->getIdentifier());

        return $consent !== null && $consent->covers(array_map(fn ($scope) => $scope->getIdentifier(), $authRequest->getScopes()));
    }

    /**
     * Undoes an authorization cut off while it ran. The client never receives
     * the code, which is revoked as well.
     *
     * A consent this request created may meanwhile back a code another of the
     * member's sessions was given, so it goes the way a disconnect would take
     * it, with every code and token that relied on it: none may outlive the
     * consent the member sees in their settings. A consent this request merged
     * into predates it and is left as it is.
     */
    protected function withdrawAuthorization(AuthorizationRequest $authRequest, ?int $createdConsentId): void
    {
        if ($authRequest instanceof ResourceAuthorizationRequest && ($codeId = $authRequest->getIssuedCodeId()) !== null) {
            AuthCode::query()->whereKey($codeId)->update(['revoked' => true, 'family_revoked' => true]);
        }

        if ($createdConsentId !== null) {
            Consent::query()->find($createdConsentId)?->revokeAccess();
        }
    }

    /**
     * When the current session's user authenticated: the creation time of the
     * session's access token. Restoring a session from a remember-me cookie
     * reuses the remember token the user got when they signed in, so this is
     * the time of that sign-in (OIDC auth_time), not of the restore.
     *
     * Returns null for guests or if the session is orphaned.
     */
    protected function sessionAuthTime(Request $request): ?Carbon
    {
        $session = $request->getAttribute('session');
        $tokenValue = $session?->get('access_token');

        if (! is_string($tokenValue) || $tokenValue === '') {
            return null;
        }

        $token = AccessToken::findValid($tokenValue);

        return $token?->created_at;
    }

    /**
     * The ticket for a re-authentication request, reusing the request's own
     * while it is still pending. Only the last few are kept per session.
     */
    protected function reAuthTicket(Session $session, ?string $ticket): string
    {
        $tickets = (array) $session->get(self::REAUTH_TICKETS, []);

        if ($ticket === null || ! $this->ticketIsCurrent($tickets[$ticket] ?? null)) {
            $ticket = bin2hex(random_bytes(16));
            $tickets[$ticket] = ['login' => $this->loginFingerprint($session), 'at' => Carbon::now()->getTimestamp()];
        }

        $session->put(self::REAUTH_TICKETS, array_slice($tickets, -10, null, true));

        return $ticket;
    }

    /**
     * Whether the session has signed in with a different login token since the
     * ticket was issued. A new login, not a later timestamp: logins can share a second.
     */
    protected function reAuthSatisfied(?Session $session, ?string $ticket): bool
    {
        $entry = $ticket === null ? null : ($session?->get(self::REAUTH_TICKETS, [])[$ticket] ?? null);

        return $this->ticketIsCurrent($entry) && ! hash_equals($entry['login'], $this->loginFingerprint($session));
    }

    /**
     * @phpstan-assert-if-true array{login: string, at: int} $entry
     */
    protected function ticketIsCurrent(mixed $entry): bool
    {
        return is_array($entry)
            && is_string($entry['login'] ?? null)
            && is_int($entry['at'] ?? null)
            && Carbon::now()->getTimestamp() - $entry['at'] <= self::REAUTH_TICKET_LIFETIME;
    }

    /**
     * Sets one parameter on a raw query string, leaving the rest as it was sent.
     */
    protected function withQueryParam(string $query, string $name, string $value): string
    {
        $pairs = array_filter(
            $query === '' ? [] : explode('&', $query),
            fn (string $pair): bool => urldecode(explode('=', $pair, 2)[0]) !== $name
        );

        $pairs[] = rawurlencode($name).'='.rawurlencode($value);

        return implode('&', $pairs);
    }

    protected function forgetReAuthTicket(?Session $session, ?string $ticket): void
    {
        if ($session === null || $ticket === null) {
            return;
        }

        $tickets = (array) $session->get(self::REAUTH_TICKETS, []);
        unset($tickets[$ticket]);
        $session->put(self::REAUTH_TICKETS, $tickets);
    }

    /**
     * A token binding a consent screen to the client and redirect target it was
     * drawn for, keyed by the session's own secret. It rides the form and is
     * rechecked on submit, so a stale approval can be told from a current one
     * with no server-side state to lose or evict. Empty when the session has no
     * token (so nothing to key on); the browser flow this guards always has one.
     *
     * @param list<string> $redirectUris
     */
    protected function consentBindingToken(?Session $session, string $clientId, array $redirectUris): string
    {
        $secret = $session?->token();

        if (! is_string($secret) || $secret === '') {
            return '';
        }

        return hash_hmac('sha256', $clientId.'|'.Consent::hashRedirectUris($redirectUris), $secret);
    }

    /**
     * Whether a submitted binding token matches the client and redirect target
     * now in force. No token at all is allowed: the rendered browser form always
     * carries one, so a token-less POST is the shipped test helper or another
     * programmatic caller, and a forged cross-site POST is already stopped by
     * the CSRF check. A token that is present but malformed or stale is refused.
     *
     * @param list<string> $redirectUris
     */
    protected function consentBindingMatches(?Session $session, mixed $submitted, string $clientId, array $redirectUris): bool
    {
        if ($submitted === null) {
            return true;
        }

        $expected = $this->consentBindingToken($session, $clientId, $redirectUris);

        return is_string($submitted) && $expected !== '' && hash_equals($expected, $submitted);
    }

    protected function loginFingerprint(?Session $session): string
    {
        $token = $session?->get('access_token');

        return is_string($token) && $token !== '' ? hash('sha256', $token) : '';
    }

    /**
     * @param list<string> $redirectUris The client's current redirect URIs.
     */
    protected function hasExistingConsent(int $userId, string $clientId, array $requestedScopes, array $redirectUris): bool
    {
        $consent = $this->activeConsent($userId, $clientId);

        // A client that changed where it sends codes (a refetched metadata
        // document, say) has to ask again.
        return $consent !== null && $consent->covers($requestedScopes) && $consent->coversRedirectUris($redirectUris);
    }

    /**
     * @param list<string> $redirectUris The client's current redirect URIs.
     * @return int|null The id of the consent row it created, or null if it
     *                  merged into an existing one.
     */
    protected function rememberConsent(int $userId, string $clientId, array $requestedScopes, array $redirectUris): ?int
    {
        $redirectUrisHash = Consent::hashRedirectUris($redirectUris);

        $find = fn (): ?Consent => Consent::query()
            ->where('user_id', $userId)
            ->where('client_id', $clientId)
            ->first();

        $existing = $find();

        if ($existing === null) {
            try {
                // In a savepoint, when in a transaction: a conflict aborts the
                // whole transaction on PostgreSQL.
                /** @var Consent $created */
                $created = Consent::query()->withSavepointIfNeeded(fn () => Consent::query()->create([
                    'user_id' => $userId,
                    'client_id' => $clientId,
                    'scopes' => $requestedScopes,
                    'redirect_uris_hash' => $redirectUrisHash,
                    'revoked' => false,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]));

                return (int) $created->id;
            } catch (UniqueConstraintViolationException) {
                // The member approved the client in another tab meanwhile:
                // this approval merges into that one. Should that consent be
                // gone again already, there is nothing to merge into, and the
                // check once the code is stored withdraws the authorization.
                $existing = $find();

                if ($existing === null) {
                    return null;
                }
            }
        }

        // Merge newly-approved scopes into the existing grant and re-activate it
        // if it was previously revoked. Scopes approved while the client had
        // other redirect URIs are dropped.
        $previous = $existing->coversRedirectUris($redirectUris) ? ($existing->scopes ?? []) : [];

        $existing->scopes = array_values(array_unique(array_merge($previous, $requestedScopes)));
        $existing->redirect_uris_hash = $redirectUrisHash;
        $existing->revoked = false;
        $existing->updated_at = Carbon::now();
        $existing->save();

        return null;
    }
}
