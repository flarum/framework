<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Auth;

use Flarum\Http\RememberAccessToken;
use Flarum\Http\Rememberer;
use Flarum\User\CredentialsRevoker;
use Flarum\User\Event\Activated;
use Flarum\User\LoginProvider;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class ResponseFactory
{
    public function __construct(
        protected Rememberer $rememberer,
        // Optional and private so subclasses that call parent::__construct($rememberer),
        // or declare a $credentials of their own, keep working.
        private ?CredentialsRevoker $credentials = null
    ) {
    }

    /**
     * Handle an OAuth callback by logging in an existing user or beginning
     * the registration flow for a new one.
     *
     * @param string   $provider              The OAuth provider name (e.g. 'github').
     * @param string   $identifier            The provider's unique identifier for this user.
     * @param callable $configureRegistration Callback that populates a {@see Registration} instance
     *                                        with data from the provider (email, username, avatar, etc.).
     * @param string   $returnTo              Validated same-origin URL to redirect to after login.
     *                                        Must be validated by the caller before being passed here.
     */
    public function make(
        string $provider,
        string $identifier,
        callable $configureRegistration,
        string $returnTo = '/'
    ): ResponseInterface {
        if ($user = LoginProvider::logIn($provider, $identifier)) {
            // A claim can revoke this link while the login runs, so check that it's still there.
            $logIn = fn () => $user->loginProviders()->where('provider', $provider)->where('identifier', $identifier)->exists()
                ? $this->makeLoggedInResponse($user, $returnTo)
                : null;

            // Only an unconfirmed account can still be claimed: hold a claim off until the session exists.
            $response = $user->is_email_confirmed ? $logIn() : $user->withCredentialsLock($logIn);

            if ($response) {
                return $response;
            }
        }

        $configureRegistration($registration = new Registration);

        $provided = $registration->getProvided();

        $user = $this->findUserToLink($provider, $identifier, $provided);
        $linked = $user ? $this->linkProvider($user, $provider, $identifier, $provided) : null;

        if ($linked !== null) {
            // Append _flarum_linked so the frontend can show a confirmation modal.
            if ($linked) {
                $separator = str_contains($returnTo, '?') ? '&' : '?';
                $returnTo .= $separator.'_flarum_linked='.urlencode($provider);
            }

            return $this->makeLoggedInResponse($user, $returnTo);
        }

        $payload = array_merge(
            (array) $registration->getPayload(),
            ['suggested' => $registration->getSuggested()]
        );

        $token = RegistrationToken::generate($provider, $identifier, $provided, $payload);
        $token->save();

        return $this->makeRegistrationResponse($token->token, $returnTo);
    }

    /**
     * Find an existing account to link this provider identity to, when it has
     * no link yet. By default that is the account with the email address the
     * provider vouched for ({@see Registration::provideTrustedEmail()}).
     *
     * An account whose email is unconfirmed is only linked if that is the address
     * the provider vouched for. Its registrant never proved they own it, so everything
     * they could sign in with is revoked first.
     *
     * Override this to change which account is linked. Returning null sends
     * the user to sign up, where an address already in use is rejected until
     * 3.0 makes email addresses non-unique (flarum/framework#4426).
     *
     * @param array<string, mixed> $provided
     */
    protected function findUserToLink(string $provider, string $identifier, array $provided): ?User
    {
        if (empty($provided['email'])) {
            return null;
        }

        $user = User::where(Arr::only($provided, 'email'))->first();

        // MySQL and MariaDB also match other mailboxes, such as one spelled with accents.
        return $user && $this->isTrustedEmail($user->email, $provided) ? $user : null;
    }

    /**
     * Private, as is the check it relies on, so that existing subclasses can't replace either by accident.
     *
     * @param array<string, mixed> $provided
     * @return bool|null Whether to tell the user that the provider was linked, or null if it can't be. Not after
     *                   a claim: the frontend says the forum password still works, and a claim replaces it.
     */
    private function linkProvider(User $user, string $provider, string $identifier, array $provided): ?bool
    {
        $credentials = $this->credentials ?? resolve(CredentialsRevoker::class);

        // Its email may have been changed or confirmed since it was found.
        $result = $user->withCredentialsLock(function (?User $current) use ($user, $provider, $identifier, $provided, $credentials): ?array {
            $trusted = $current && $this->isTrustedEmail($current->email, $provided);

            // A subclass may find an account by something other than its email, but only
            // one that was confirmed already: otherwise its owner may just have claimed it.
            $foundByOtherMeans = $user->is_email_confirmed && ! $this->isTrustedEmail($user->email, $provided);

            if (! $trusted && ! ($foundByOtherMeans && $current?->is_email_confirmed)) {
                return null;
            }

            $claim = ! $current->is_email_confirmed;

            if ($claim) {
                $current->is_email_confirmed = true;
                $credentials->revoke($current);
            }

            // The same login may have run twice at once, and linked it already.
            $link = $current->loginProviders()->firstOrCreate(['provider' => $provider, 'identifier' => $identifier]);

            if (! $link->exists) {
                throw new RuntimeException('The login provider could not be linked.');
            }

            return [$claim, $link->wasRecentlyCreated];
        });

        if (! $result) {
            return null;
        }

        [$claimed, $isNew] = $result;

        // After the commit, so listeners (e.g. dropping websocket connections) see the claim.
        if ($claimed) {
            $user->refresh();

            $credentials->announce($user, $user, new Activated($user, $user));
        }

        return $isNew && ! $claimed;
    }

    /**
     * @param array<string, mixed> $provided
     */
    private function isTrustedEmail(?string $email, array $provided): bool
    {
        // ASCII only: Unicode folding also turns some other characters, such as the Kelvin sign, into plain letters.
        return isset($provided['email'])
            && strtolower((string) $email) === strtolower((string) $provided['email']);
    }

    /**
     * Build a redirect response for a successfully authenticated existing user.
     * Sets the remember-me cookie so the session is established on the next request.
     *
     * Override this method to customise the login redirect or cookie behaviour.
     */
    protected function makeLoggedInResponse(User $user, string $returnTo): ResponseInterface
    {
        $token = RememberAccessToken::generate($user->id);

        $response = new RedirectResponse($returnTo ?: '/');

        return $this->rememberer->remember($response, $token);
    }

    /**
     * Build a redirect response that triggers the registration modal on the frontend.
     *
     * The `_flarum_auth` query parameter carries the registration token. The frontend
     * detects this parameter on boot, strips it from the URL, and opens the SignUpModal
     * pre-populated with data from the provider.
     *
     * Override this method to customise how the registration handoff is communicated
     * to the frontend.
     */
    protected function makeRegistrationResponse(string $token, string $returnTo): ResponseInterface
    {
        $base = $returnTo ?: '/';

        // Append _flarum_auth without clobbering any existing query params on returnTo.
        $separator = str_contains($base, '?') ? '&' : '?';

        return new RedirectResponse($base.$separator.'_flarum_auth='.urlencode($token));
    }
}
