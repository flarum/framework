<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Http\AccessToken;
use Flarum\Http\DeveloperAccessToken;
use Flarum\Http\Event\DeveloperTokenCreated;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\RequestUtil;
use Flarum\Http\SessionAccessToken;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Jenssegers\Agent\Agent;

/**
 * @extends AbstractDatabaseResource<AccessToken>
 */
class AccessTokenResource extends AbstractDatabaseResource
{
    public function __construct(
        protected TranslatorInterface $translator
    ) {
    }

    public function type(): string
    {
        return 'access-tokens';
    }

    public function model(): string
    {
        return AccessToken::class;
    }

    public function scope(Builder $query, \Tobyz\JsonApiServer\Context $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    public function newModel(\Tobyz\JsonApiServer\Context $context): object
    {
        if ($context->creating(self::class)) {
            $token = DeveloperAccessToken::make($context->getActor()->id);
            $token->last_activity_at = null;

            return $token;
        }

        return parent::newModel($context);
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->authenticated()
                ->can('createAccessToken'),
            Endpoint\Delete::make()
                ->authenticated(),
            Endpoint\Index::make()
                ->authenticated()
                // `canDelete` asks the policy about each token's owner, which reads their groups.
                ->eagerLoad(['owner.groups'])
                // Serializing an included owner checks `editCredentials`, which reads their groups.
                ->eagerLoadWhenIncluded(['user' => ['user.groups']])
                ->paginate(),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('token')
                ->visible(function (#[\SensitiveParameter] AccessToken $token, Context $context) {
                    return $context->getActor()->id === $token->user_id && ! in_array('token', $token->getHidden(), true);
                }),
            Schema\Integer::make('userId'),
            Schema\Relationship\ToOne::make('user')
                ->includable()
                ->ui(['column' => 90, 'display' => 'username', 'label' => 'core.admin.access_tokens.columns.user']),
            Schema\Str::make('type')
                ->ui(['column' => 80, 'label' => 'core.admin.access_tokens.columns.type']),
            Schema\DateTime::make('createdAt')
                ->ui(['column' => 50, 'label' => 'core.admin.access_tokens.columns.created_at']),
            Schema\DateTime::make('lastActivityAt')
                ->ui(['column' => 40, 'label' => 'core.admin.access_tokens.columns.last_activity_at']),
            Schema\Boolean::make('isCurrent')
                ->get(function (#[\SensitiveParameter] AccessToken $token, Context $context) {
                    return RequestUtil::getAccessToken($context->request)?->id === $token->id;
                }),
            Schema\Boolean::make('isSessionToken')
                ->get(function (#[\SensitiveParameter] AccessToken $token) {
                    return in_array($token->type, [SessionAccessToken::$type, RememberAccessToken::$type], true);
                }),
            // Mirrors `delete()`: a token header may revoke the token it authenticated with.
            Schema\Boolean::make('canDelete')
                ->get(fn (#[\SensitiveParameter] AccessToken $token, Context $context) => ! $this->isCurrentSession($token, $context)
                    && $context->getActor()->can('revoke', $token)),
            Schema\Str::make('title')
                ->writableOnCreate()
                ->requiredOnCreate()
                ->maxLength(255)
                ->ui(['column' => 75, 'label' => 'core.admin.access_tokens.columns.title']),
            Schema\Str::make('lastIpAddress')
                ->ui(['column' => 60, 'label' => 'core.admin.access_tokens.columns.last_ip_address']),
            Schema\Str::make('device')
                ->ui(['column' => 70, 'label' => 'core.admin.access_tokens.columns.device'])
                ->nullable()
                ->get(fn (#[\SensitiveParameter] AccessToken $token) => $this->describeDevice($token->last_user_agent)),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('createdAt'),
            SortColumn::make('lastActivityAt'),
        ];
    }

    protected function isCurrentSession(#[\SensitiveParameter] AccessToken $token, \Tobyz\JsonApiServer\Context $context): bool
    {
        /** @var Session|null $session */
        $session = $context->request->getAttribute('session');

        return $session !== null && $token->token === $session->get('access_token');
    }

    protected function describeDevice(?string $userAgent): ?string
    {
        // Clients can send any bytes, and JSON can't encode invalid UTF-8.
        $userAgent = trim(mb_scrub($userAgent ?? '', 'UTF-8'));

        // Given an empty user agent, Agent falls back to the current request's, which is the viewer's.
        if (! $userAgent) {
            return null;
        }

        $agent = new Agent();
        $agent->setUserAgent($userAgent);

        $browser = $agent->browser();
        $os = $agent->platform();

        // Agent's catch-all for the "Mozilla/5.0" that bots and scripts send too.
        if ($browser === 'Mozilla') {
            $browser = false;
        }

        if ($browser && $os) {
            return $this->translator->trans('core.forum.security.browser_on_operating_system', compact('browser', 'os'));
        }

        return $browser ?: $os ?: $userAgent;
    }

    public function created(object $model, \Tobyz\JsonApiServer\Context $context): ?object
    {
        $this->events->dispatch(new DeveloperTokenCreated($model));

        return parent::created($model, $context);
    }

    /**
     * @param AccessToken $model
     * @param \Flarum\Api\Context $context
     * @throws PermissionDeniedException
     */
    public function delete(object $model, \Tobyz\JsonApiServer\Context $context): void
    {
        // Current session should only be terminated through logout.
        if ($this->isCurrentSession($model, $context)) {
            throw new PermissionDeniedException();
        }

        // Don't give away the existence of the token.
        if ($context->getActor()->cannot('revoke', $model)) {
            throw new ModelNotFoundException();
        }

        $model->delete();
    }
}
