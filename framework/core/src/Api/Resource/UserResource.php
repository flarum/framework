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
use Flarum\Bus\Dispatcher;
use Flarum\Foundation\ValidationException;
use Flarum\Group\Group;
use Flarum\Http\SlugManager;
use Flarum\Image\ImageResolution;
use Flarum\Locale\LocaleManager;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\Notification;
use Flarum\Notification\NotificationSyncer;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\AvatarUploader;
use Flarum\User\AvatarValidator;
use Flarum\User\Command\DeleteAvatar;
use Flarum\User\Command\UploadAvatar;
use Flarum\User\Event\Deleting;
use Flarum\User\Event\GroupsChanged;
use Flarum\User\Event\RegisteringFromProvider;
use Flarum\User\Event\Saving;
use Flarum\User\Exception\NotAuthenticatedException;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\PasswordConfirmation;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @extends AbstractDatabaseResource<User>
 */
class UserResource extends AbstractDatabaseResource
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected SlugManager $slugManager,
        protected SettingsRepositoryInterface $settings,
        protected ImageManager $imageManager,
        protected AvatarUploader $avatarUploader,
        protected AvatarValidator $imageValidator,
        protected Dispatcher $bus,
        protected LocaleManager $locales,
        protected PasswordConfirmation $passwordConfirmation,
    ) {
    }

    public function type(): string
    {
        return 'users';
    }

    public function model(): string
    {
        return User::class;
    }

    public function scope(Builder $query, \Tobyz\JsonApiServer\Context $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    public function find(string $id, \Tobyz\JsonApiServer\Context $context): ?object
    {
        $actor = $context->getActor();

        if (Arr::get($context->request->getQueryParams(), 'bySlug', false)) {
            $user = $this->slugManager->forResource(User::class)->fromSlug($id, $actor);
        } else {
            $query = $this->query($context);

            if (! $this->idCanBeKey($query->getModel(), $id)) {
                return null;
            }

            $user = $query->findOrFail($id);
        }

        return $user;
    }

    public function newModel(\Tobyz\JsonApiServer\Context $context): object
    {
        $user = parent::newModel($context);

        // Someone signing up has already chosen a language for the interface,
        // so start their account in it: otherwise the activation email, which
        // reads this preference, always goes out in the forum's default.
        // An explicit `preferences.locale` in the request still wins, since
        // fields are applied after this.
        if ($context->getActor()->isGuest()) {
            $locale = Arr::get($context->request->getCookieParams(), 'locale');

            if ($locale && $this->locales->hasLocale($locale)) {
                $user->setPreference('locale', $locale);
            }
        }

        return $user;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->visible(function (Context $context): bool {
                    if (! $this->settings->get('allow_sign_up')) {
                        return $context->getActor()->isAdmin();
                    }

                    return true;
                }),
            Endpoint\Update::make()
                ->visible(function (User $user, Context $context): bool {
                    $actor = $context->getActor();
                    $body = $context->body();

                    // Require the user's current password if they are attempting to change
                    // their own email address.

                    if (isset($body['data']['attributes']['email']) && $actor->id === $user->id) {
                        if (! $this->passwordConfirmation->check($actor, Arr::get($body, 'meta.password'))) {
                            throw new NotAuthenticatedException;
                        }
                    }

                    $actor->assertRegistered();

                    return true;
                })
                ->defaultInclude(['groups'])
                ->eagerLoad(['groups']),
            Endpoint\Delete::make()
                ->authenticated()
                ->can('delete'),
            Endpoint\Show::make()
                ->defaultInclude(['groups'])
                ->eagerLoad(['groups']),
            Endpoint\Index::make()
                ->can('searchUsers')
                ->defaultInclude(['groups'])
                ->eagerLoad(['groups'])
                ->paginate(),
            Endpoint\Endpoint::make('avatar.upload')
                ->route('POST', '/{id}/avatar')
                ->authenticated()
                ->can('editAvatar')
                ->action(function (Context $context) {
                    $file = Arr::get($context->request->getUploadedFiles(), 'avatar');

                    if (! $file instanceof UploadedFileInterface) {
                        throw new ValidationException([
                            'avatar' => str_replace(':attribute', 'avatar', $this->translator->trans('validation.required')),
                        ]);
                    }

                    /** @var User $user */
                    $user = $context->model;

                    return $this->bus->dispatch(
                        new UploadAvatar($user->id, $file, $context->getActor())
                    );
                }),
            Endpoint\Endpoint::make('avatar.delete')
                ->route('DELETE', '/{id}/avatar')
                ->authenticated()
                ->can('editAvatar')
                ->action(function (Context $context) {
                    /** @var User $user */
                    $user = $context->model;

                    return $this->bus->dispatch(
                        new DeleteAvatar($user->id, $context->getActor())
                    );
                }),
            Endpoint\Endpoint::make('notificationPreferences.reset')
                ->route('DELETE', '/{id}/notification-preferences')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var User $user */
                    $user = $context->model;

                    // Only the user themselves, the same rule as the `preferences` field.
                    if ($context->getActor()->id !== $user->id) {
                        throw new PermissionDeniedException();
                    }

                    // Every key a driver registers a default for, built the way it is
                    // registered, then dropped in one save so the defaults apply again.
                    $keys = [];

                    foreach (array_keys(Notification::getSubjectModels()) as $type) {
                        foreach (array_keys(NotificationSyncer::getNotificationDrivers()) as $driver) {
                            $keys[] = User::getNotificationPreferenceKey($type, $driver);
                        }
                    }

                    $user->forgetPreferences($keys);
                    $user->save();

                    return $user;
                }),
        ];
    }

    public function fields(): array
    {
        $translator = $this->translator;

        return [
            Schema\Str::make('username')
                ->description('Unique handle of 3 to 30 letters, digits, underscores or hyphens.')
                ->requiredOnCreateWithout(['token'])
                ->rule('filled', fn (Context $context): bool => $context->updating())
                ->unique('users', 'username', true)
                ->regex('/^(?![0-9]*$)[a-z0-9_-]+$/iD')
                ->validationMessages([
                    'username.regex' => $translator->trans('core.api.invalid_username_message'),
                    'username.required_without' => $translator->trans('validation.required', ['attribute' => $translator->trans('validation.attributes.username')])
                ])
                ->minLength(3)
                ->maxLength(30)
                ->ui(['column' => 90, 'label' => 'core.admin.users.grid.columns.username.title'])
                ->writable(function (User $user, Context $context): bool {
                    return $context->creating()
                        || $context->getActor()->can('editCredentials', $user);
                })
                ->set(function (User $user, string $value): void {
                    if ($user->exists) {
                        $user->rename($value);
                    } else {
                        $user->username = $value;
                    }
                }),
            Schema\Str::make('email')
                ->description('Only visible to the user themselves and to those allowed to edit credentials.')
                ->requiredOnCreateWithout(['token'])
                ->rule('filled', fn (Context $context): bool => $context->updating())
                ->validationMessages([
                    'email.required_without' => $translator->trans('validation.required', ['attribute' => $translator->trans('validation.attributes.email')])
                ])
                ->email(['filter'])
                ->unique('users', 'email', true)
                ->visible(function (User $user, Context $context): bool {
                    // Check the cheap self comparison before the editCredentials
                    // policy, which would otherwise read $user->groups (isAdmin) for
                    // every serialized user.
                    return $context->getActor()->id === $user->id
                        || $context->getActor()->can('editCredentials', $user);
                })
                ->writable(function (User $user, Context $context): bool {
                    return $context->creating()
                        || $context->getActor()->id === $user->id
                        || $context->getActor()->can('editCredentials', $user);
                })
                ->set(function (User $user, string $value, Context $context): void {
                    if ($user->exists) {
                        $isSelf = $context->getActor()->id === $user->id;

                        if ($isSelf) {
                            $user->requestEmailChange($value);
                        } else {
                            $context->getActor()->assertCan('editCredentials', $user);
                            $user->changeEmail($value);
                        }
                    } else {
                        $user->email = $value;
                    }
                }),
            Schema\Boolean::make('isEmailConfirmed')
                ->visible(function (User $user, Context $context): bool {
                    return $context->getActor()->id === $user->id
                        || $context->getActor()->can('editCredentials', $user);
                })
                ->writable(fn (User $user, Context $context): bool => $context->getActor()->isAdmin())
                ->set(function (User $user, $value, Context $context): void {
                    if (! empty($value) && ($context->updating() || $context->getActor()->isAdmin())) {
                        $user->activate();
                    }
                }),

            Schema\DateTime::make('emailBouncedAt')
                ->nullable()
                // Visible to the user themselves (so the forum can prompt them
                // to fix their address) and to admins who can edit credentials.
                ->visible(function (User $user, Context $context): bool {
                    return $context->getActor()->id === $user->id
                        || $context->getActor()->can('editCredentials', $user);
                })
                // Admins can clear a bounce flag (e.g. a provider glitch) by
                // writing null; they cannot set an arbitrary bounce timestamp.
                ->writable(fn (User $user, Context $context): bool => $context->getActor()->isAdmin())
                // Only clearable, so no date input.
                ->ui(['widget' => 'hidden'])
                ->set(function (User $user, $value, Context $context): void {
                    if (empty($value)) {
                        $user->clearEmailBounce();
                    }
                }),

            Schema\Str::make('emailBounceReason')
                // Reason is only exposed to admins; the user just needs to know
                // that delivery failed, not the raw provider message.
                ->visible(fn (User $user, Context $context): bool => $context->getActor()->can('editCredentials', $user)),
            Schema\Str::make('password')
                ->description('Write-only. At least 8 characters.')
                ->requiredOnCreateWithout(['token'])
                ->validationMessages([
                    'password.required_without' => $translator->trans('validation.required', ['attribute' => $translator->trans('validation.attributes.password')])
                ])
                ->rule('filled')
                ->minLength(8)
                ->visible(false)
                ->writable(function (User $user, Context $context): bool {
                    return $context->creating()
                        || $context->getActor()->can('editCredentials', $user);
                })
                ->set(function (User $user, ?string $value): void {
                    if ($user->exists) {
                        $user->changePassword($value);
                    } else {
                        $user->password = $value;
                    }
                }),
            // Registration token.
            Schema\Str::make('token')
                ->description('Write-only: a registration token from an external sign-in, used instead of a password when signing up.')
                ->visible(false)
                ->ui(['widget' => 'hidden'])
                ->writable(function (User $user, Context $context): bool {
                    return $context->creating();
                })
                ->set(function (User $user, ?string $value, Context $context): void {
                    // Not a truthiness check: `required_without` counts "0" as a token.
                    if ($value !== null && $value !== '') {
                        /** @var RegistrationToken $token */
                        $token = RegistrationToken::validOrFail($value);

                        $context->setParam('token', $token);
                        $user->password ??= Str::random(20);

                        $this->applyToken($user, $token, $context);
                    }
                })
                ->save(fn (): null => null),
            // The colour scheme a guest chose before signing up. The browser
            // keeps it for the tab only, so the sign-up form sends it along.
            Schema\Str::make('colorScheme')
                ->description('Write-only, when signing up: the color scheme preference to start with.')
                ->visible(false)
                ->ui(['widget' => 'hidden'])
                ->writable(fn (User $user, Context $context): bool => $context->creating())
                ->regex('/^[a-z0-9-]+$/i')
                ->maxLength(50)
                ->set(fn (User $user, string $value): User => $user->setPreference('colorScheme', $value)),
            Schema\Str::make('displayName')
                ->description('The name shown on the forum. It may differ from the username.')
                ->ui(['column' => 85, 'label' => 'core.admin.users.grid.columns.display_name.title']),
            Schema\Str::make('avatarUrl'),
            Schema\Str::make('avatarSrcset')
                ->description('Avatar image sources for different pixel densities, in HTML srcset format.'),
            Schema\Boolean::make('hasUploadedAvatar'),
            Schema\Str::make('slug')
                ->description('The slug used in the user\'s profile URL.')
                ->get(function (User $user): string {
                    return $this->slugManager->forResource(User::class)->toSlug($user);
                }),
            Schema\DateTime::make('joinTime')
                ->description('When the user signed up.')
                ->property('joined_at')
                ->ui(['column' => 80, 'label' => 'core.admin.users.grid.columns.join_time.title']),
            Schema\Integer::make('discussionCount')
                ->description('Number of discussions the user has started.'),
            Schema\Integer::make('commentCount')
                ->description('Number of comment posts the user has made.'),
            Schema\DateTime::make('lastSeenAt')
                ->description('When the user was last online. Hidden when they do not disclose their online status.')
                ->visible(function (User $user, Context $context): bool {
                    return $user->getPreference('discloseOnline') || $context->getActor()->can('viewLastSeenAt', $user);
                }),

            Schema\DateTime::make('markedAllAsReadAt')
                ->description('When you last marked all discussions as read. Set any date to mark everything as read now.')
                ->visible(fn (User $user, Context $context): bool => ($context->collection instanceof self || $context->collection instanceof ForumResource) && $context->getActor()->id === $user->id)
                ->writable(fn (User $user, Context $context): bool => $context->getActor()->id === $user->id)
                ->set(function (User $user, $value): void {
                    if (! empty($value)) {
                        $user->markAllAsRead();
                    }
                }),

            Schema\Integer::make('unreadNotificationCount')
                ->visible(fn (User $user, Context $context): bool => ($context->collection instanceof self || $context->collection instanceof ForumResource) && $context->getActor()->id === $user->id)
                ->get(function (User $user): int {
                    return $user->getUnreadNotificationCount();
                }),
            Schema\Integer::make('newNotificationCount')
                ->description('Unread notifications that arrived since you last opened your notifications.')
                ->visible(fn (User $user, Context $context): bool => ($context->collection instanceof self || $context->collection instanceof ForumResource) && $context->getActor()->id === $user->id)
                ->get(function (User $user): int {
                    return $user->getNewNotificationCount();
                }),
            Schema\Arr::make('preferences')
                ->description('Your preferences as key/value pairs, such as notification settings. Only on your own user.')
                ->visible(fn (User $user, Context $context): bool => ($context->collection instanceof self || $context->collection instanceof ForumResource) && $context->getActor()->id === $user->id)
                ->writable(fn (User $user, Context $context): bool => $context->getActor()->id === $user->id)
                ->set(function (User $user, array $value): void {
                    foreach ($value as $k => $v) {
                        $user->setPreference($k, $v);
                    }
                }),

            Schema\Boolean::make('isAdmin')
                ->description('Whether you are an administrator. Only on your own user.')
                ->visible(fn (User $user, Context $context): bool => ($context->collection instanceof self || $context->collection instanceof ForumResource) && $context->getActor()->id === $user->id)
                ->get(fn (User $user, Context $context): bool => $context->getActor()->isAdmin()),

            Schema\Boolean::make('canEdit')
                ->get(function (User $user, Context $context): bool {
                    return $context->getActor()->can('edit', $user);
                }),
            Schema\Boolean::make('canEditAvatar')
                ->get(function (User $user, Context $context): bool {
                    return $context->getActor()->can('editAvatar', $user);
                }),
            Schema\Boolean::make('canEditCredentials')
                ->get(function (User $user, Context $context): bool {
                    return $context->getActor()->can('editCredentials', $user);
                }),
            Schema\Boolean::make('canEditGroups')
                ->get(function (User $user, Context $context): bool {
                    return $context->getActor()->can('editGroups', $user);
                }),
            Schema\Boolean::make('canModerateAccessTokens')
                ->get(function (User $user, Context $context) {
                    return $context->getActor()->can('moderateAccessTokens', $user);
                }),
            Schema\Boolean::make('canDelete')
                ->get(function (User $user, Context $context): bool {
                    return $context->getActor()->can('delete', $user);
                }),

            Schema\Relationship\ToMany::make('groups')
                ->description('The groups the user belongs to. Hidden groups are left out unless you may see them.')
                // Whether a user is an admin, and what else they may do, is
                // read from this relation (isAdmin(), hasPermission()) by the
                // policies that decide what is serialized about them, so it
                // must hold every group they are in, including the hidden
                // ones the actor may not see. Those are left out below.
                ->withoutRelatedScope()
                ->ui(['column' => 70, 'display' => 'nameSingular', 'label' => 'core.admin.users.grid.columns.group_badges.title'])
                ->get(function (User $user, Context $context) {
                    // Read the (eager-)loaded relation instead of issuing a fresh
                    // query per serialized user. Hidden groups are filtered in PHP
                    // for actors that cannot view them, so the relation can be
                    // eager-loaded once for the whole payload (see the endpoints'
                    // eagerLoad of `groups`). Note: isAdmin() also reads $user->groups,
                    // so the relation must contain all groups (filtering happens here).
                    $groups = $user->groups;

                    if (! $context->getActor()->can('viewHiddenGroups')) {
                        // values() re-indexes after filtering so the result stays a
                        // sequential list (JSON array) rather than a keyed object.
                        $groups = $groups->filter(fn (Group $group): bool => ! $group->is_hidden)->values();
                    }

                    return $groups->all();
                })
                ->writable(fn (User $user, Context $context): bool => $context->updating() && $context->getActor()->can('editGroups', $user))
                ->includable()
                ->set(function (User $user, $value, Context $context): void {
                    $actor = $context->getActor();

                    $oldGroups = $user->groups()->get()->all();
                    $oldGroupIds = array_map(fn (Group $group): int => (int) $group->id, $oldGroups);

                    // The relationship resolves each identifier to a group that
                    // exists, so compare the ids of those groups, never the raw
                    // identifiers the request sent.
                    $newGroupIds = array_map(fn (Group $group): int => (int) $group->id, $value);

                    // An actor who can't see hidden groups is never sent them,
                    // so the groups they save leave those out. Keep them rather
                    // than remove groups the actor doesn't know about.
                    if (! $actor->can('viewHiddenGroups')) {
                        foreach ($oldGroups as $group) {
                            if ($group->is_hidden && ! in_array((int) $group->id, $newGroupIds, true)) {
                                $newGroupIds[] = (int) $group->id;
                            }
                        }
                    }

                    // Ensure non-admins aren't adding/removing admins
                    $adminChanged = in_array(Group::ADMINISTRATOR_ID, array_diff($oldGroupIds, $newGroupIds), true)
                        || in_array(Group::ADMINISTRATOR_ID, array_diff($newGroupIds, $oldGroupIds), true);
                    $actor->assertPermission(! $adminChanged || $actor->isAdmin());

                    $user->raise(
                        new GroupsChanged($user, $oldGroups)
                    );

                    $user->afterSave(function (User $user) use ($newGroupIds): void {
                        $user->groups()->sync($newGroupIds);
                        $user->unsetRelation('groups');
                    });
                })
                // The setter syncs the groups itself, so skip the default save,
                // which would sync only the groups the request sent.
                ->save(fn (): null => null),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('username'),
            SortColumn::make('commentCount'),
            SortColumn::make('discussionCount'),
            SortColumn::make('lastSeenAt')
                ->visible(function (Context $context): bool {
                    return $context->getActor()->hasPermission('user.viewLastSeenAt');
                }),
            SortColumn::make('joinedAt'),
        ];
    }

    /** @param User $model */
    public function create(object $model, \Tobyz\JsonApiServer\Context $context): object
    {
        try {
            return parent::create($model, $context);
        } catch (Throwable $e) {
            if (! $model->exists) {
                $this->deleteUnusedAvatar($model);
            }

            throw $e;
        }
    }

    /** @param User $model */
    public function saved(object $model, \Tobyz\JsonApiServer\Context $context): ?object
    {
        if (($token = $context->getParam('token')) instanceof RegistrationToken) {
            $this->fulfillToken($model, $token);
        }

        return parent::saved($model, $context);
    }

    public function deleting(object $model, \Tobyz\JsonApiServer\Context $context): void
    {
        $this->events->dispatch(
            new Deleting($model, $context->getActor(), [])
        );
    }

    public function saving(object $model, \Tobyz\JsonApiServer\Context $context): ?object
    {
        $this->events->dispatch(
            new Saving($model, $context->getActor(), Arr::get($context->body(), 'data', []))
        );

        if (($token = $context->getParam('token')) instanceof RegistrationToken) {
            $this->assertCanRegister($model, $token, $context);
        }

        return $model;
    }

    /**
     * Whether a username from a login provider could be registered as it is.
     * Not answered while sign-up is closed, as it would reveal who has an account.
     *
     * @internal
     */
    public function canUseProvidedUsername(mixed $username, ServerRequestInterface $request): bool
    {
        /** @var Endpoint\Create $endpoint */
        $endpoint = Arr::first($this->resolveEndpoints(), fn ($endpoint): bool => $endpoint instanceof Endpoint\Create);

        $context = (new Context($this->api, $request))
            ->withCollection($this)
            ->withResource($this)
            ->withEndpoint($endpoint);

        return ! $endpoint->isVisible($context)
            || $this->validationError('username', $username, $context->withModel(new User)) === null;
    }

    /**
     * With a registration token, the provider or a listener may supply the
     * username and email, so they are only known just before saving.
     *
     * @throws ValidationException
     */
    private function assertCanRegister(User $user, #[\SensitiveParameter] RegistrationToken $token, Context $context): void
    {
        // A listener may set a name the field's other rules wouldn't allow.
        $isProvided = (string) $user->username === (string) ($token->user_attributes['username'] ?? '');

        $errors = array_filter([
            'username' => $this->validationError('username', $user->username, $context, onlyUnique: ! $isProvided),
            'email' => $this->validationError('email', $user->email, $context, onlyUnique: true),
        ]);

        if ($errors === []) {
            return;
        }

        $this->deleteUnusedAvatar($user);

        throw new ValidationException($errors);
    }

    /**
     * A provider's avatar is stored before the user is, and nothing else would
     * remove it when they can't be.
     */
    private function deleteUnusedAvatar(User $user): void
    {
        if ($avatarPath = $user->getAttributes()['avatar_url'] ?? null) {
            $this->avatarUploader->deleteAllVariants($avatarPath);
        }
    }

    /**
     * Check a value against the field's own rules, which extensions may change.
     * A blank one is refused even if those rules don't.
     */
    private function validationError(string $name, mixed $value, Context $context, bool $onlyUnique = false): ?string
    {
        /** @var Schema\Str $field */
        $field = $context->fields($this)[$name];
        $rules = $onlyUnique ? $field->getUniqueRules($context) : $field->getValidationRules($context)[$name];

        $validator = $this->validationFactory()->make(
            [$name => $value],
            [$name => ['required', ...$rules]],
            $field->getValidationMessages($context),
            $field->getValidationAttributes($context) + [$name => $this->translator->trans("validation.attributes.$name")]
        );

        return $validator->fails() ? implode(' ', $validator->errors()->get($name)) : null;
    }

    private function applyToken(User $user, #[\SensitiveParameter] RegistrationToken $token, Context $context): void
    {
        $attributes = $token->user_attributes;

        foreach ($attributes as $k => $v) {
            if ($k === 'avatar_url') {
                $url2x = $attributes['avatar_url_2x'] ?? null;
                $url3x = $attributes['avatar_url_3x'] ?? null;
                $this->uploadAvatarFromUrl($user, $v, $url2x, $url3x);
                continue;
            }

            // These are handled above alongside avatar_url.
            if ($k === 'avatar_url_2x' || $k === 'avatar_url_3x') {
                continue;
            }

            // The visitor's own choice stands in for a provided name that can't be used.
            if ($k === 'username' && $user->username !== null && $this->validationError('username', $v, $context) !== null) {
                continue;
            }

            $user->$k = $v;

            if ($k === 'email') {
                $user->activate();
            }
        }

        $this->events->dispatch(
            new RegisteringFromProvider($user, $token->provider, $token->payload)
        );
    }

    /**
     * @throws ValidationException
     */
    private function uploadAvatarFromUrl(User $user, string $url, ?string $url2x = null, ?string $url3x = null): void
    {
        $this->assertValidAvatarUrl($url, 'avatar_url');

        $url2x = $this->validHiDpiAvatarUrl($url2x, 'avatar_url_2x');
        $url3x = $this->validHiDpiAvatarUrl($url3x, 'avatar_url_3x');

        $image = $this->readAvatarFromUrl($url);

        if ($image === null) {
            return;
        }

        // If the OAuth driver provided explicit HiDPI URLs, fetch and store them directly.
        if ($url2x !== null || $url3x !== null) {
            $image2x = $url2x !== null ? $this->readAvatarFromUrl($url2x) : null;
            $image3x = $url3x !== null ? $this->readAvatarFromUrl($url3x) : null;

            $this->avatarUploader->uploadPresized($user, $image, $image2x, $image3x);
        } else {
            $this->avatarUploader->upload($user, $image);
        }
    }

    /**
     * The registrant can't change a URL the provider put in the token, so an
     * invalid HiDPI variant is dropped rather than blocking sign-up.
     */
    private function validHiDpiAvatarUrl(?string $url, string $attribute): ?string
    {
        if ($url === null) {
            return null;
        }

        try {
            $this->assertValidAvatarUrl($url, $attribute);
        } catch (ValidationException $e) {
            $this->api->getContainer()->make(LoggerInterface::class)->warning(
                "Skipped the $attribute avatar: ".$e->getAttributes()[$attribute]
            );

            return null;
        }

        return $url;
    }

    /**
     * @throws ValidationException
     */
    private function assertValidAvatarUrl(string $url, string $attribute): void
    {
        // No DNS here, so the result doesn't depend on the resolver. Hostnames
        // are checked against their resolved address when the avatar is
        // fetched, where a failure skips the avatar instead of blocking sign-up.
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            throw new ValidationException([
                $attribute => 'Provided avatar URL must be a valid URI.',
            ]);
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (! in_array(strtolower((string) $scheme), ['http', 'https'], true)) {
            throw new ValidationException([
                $attribute => "Provided avatar URL must have scheme http or https. Scheme provided was $scheme.",
            ]);
        }

        $literal = trim($host, '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP) && ! self::isAllowedIp($literal)) {
            throw new ValidationException([
                $attribute => 'Provided avatar URL must not point at a loopback, link-local or reserved address.',
            ]);
        }
    }

    private function readAvatarFromUrl(string $url): ?ImageInterface
    {
        $contents = $this->retrieveAvatarFromUrl($url);

        if (
            $contents === null
            || ! $this->withinMaxResolution($contents)
            || ! $this->imageValidator->allowsContents($contents)
        ) {
            return null;
        }

        try {
            return $this->imageManager->read($contents);
        } catch (Throwable $e) {
            // The registrant can't change the provider's picture, so one that
            // can't be decoded is skipped rather than blocking sign-up.
            $this->api->getContainer()->make(LoggerInterface::class)->warning(
                'Skipped an avatar from '.parse_url($url, PHP_URL_HOST).': it could not be decoded ('.$e->getMessage().').'
            );

            return null;
        }
    }

    private function retrieveAvatarFromUrl(string $url): ?string
    {
        // Without cURL we cannot pin the connection to the checked address.
        if (! $this->canPinConnections()) {
            $this->api->getContainer()->make(LoggerInterface::class)->warning(
                'Skipped downloading an avatar from a URL: PHP\'s cURL extension (with curl_exec enabled) is needed to download it safely, and is not available.'
            );

            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        // Match Guzzle's normalized hostname when constructing the DNS pin.
        $host = strtolower($host);

        // Resolve the host and reject it if it points at a link-local, loopback
        // or otherwise reserved address (e.g. the cloud metadata endpoint
        // 169.254.169.254). Private LAN ranges (RFC1918) are intentionally left
        // reachable so Flarum keeps working behind Docker networks, reverse
        // proxies and internal CDNs.
        $ip = $this->resolveToAllowedIp($host);

        if ($ip === null) {
            $this->api->getContainer()->make(LoggerInterface::class)->warning(
                "Skipped downloading an avatar from $host: it did not resolve to an allowed address."
            );

            return null;
        }

        $scheme = strtolower(parse_url($url, PHP_URL_SCHEME) ?? '');
        $port = parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80);

        $maxSizeBytes = $this->imageValidator->getMaxSize() * 1024;

        $sink = Utils::streamFor('');

        $options = [
            'handler' => HandlerStack::create(new CurlHandler()),
            'allow_redirects' => false,
            'timeout' => 5,
            // cURL buffers the response before returning it. Cap each write so
            // oversized bodies are aborted during the transfer, not afterwards.
            'sink' => FnStream::decorate($sink, [
                'write' => function (string $data) use ($sink, $maxSizeBytes): int {
                    if ($sink->tell() + strlen($data) > $maxSizeBytes) {
                        return 0;
                    }

                    return $sink->write($data);
                },
            ]),
        ];

        // This pins direct connections. Configured proxies are still honored
        // and are responsible for resolving and enforcing their destinations.
        // Literal IPs need no DNS override; older cURL versions cannot parse
        // IPv6 literals in the host component of a CURLOPT_RESOLVE entry.
        if (! filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            // Unbracketed IPv6 addresses also work with libcurl before 7.57.
            $options['curl'] = [CURLOPT_RESOLVE => ["$host:$port:$ip"]];
        }

        $client = new Client($options);

        try {
            $response = $client->get($url);
        } catch (\Exception) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        return (string) $response->getBody();
    }

    /**
     * @internal
     */
    protected function canPinConnections(): bool
    {
        return defined('CURLOPT_RESOLVE') && function_exists('curl_init') && function_exists('curl_exec');
    }

    /**
     * Resolve a hostname (or accept a literal IP) and return the first address
     * that is safe to connect to, or null if the host is unresolvable or only
     * resolves to blocked (link-local / loopback / reserved) addresses.
     *
     * @internal
     */
    protected function resolveToAllowedIp(string $host): ?string
    {
        $literal = trim($host, '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP)) {
            return self::isAllowedIp($literal) ? $literal : null;
        }

        $ips = array_merge(
            gethostbynamel($host) ?: [],
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')
        );

        foreach ($ips as $ip) {
            if (self::isAllowedIp($ip)) {
                return $ip;
            }
        }

        return null;
    }

    /**
     * Whether an IP address is safe for Flarum to issue a server-side request
     * to. Link-local, loopback and other reserved ranges are rejected; private
     * LAN ranges (RFC1918) are intentionally allowed so internal and Docker
     * hosts keep working.
     */
    private static function isAllowedIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Cheaply reject images that exceed the maximum resolution, over all of
     * their frames, before they are decoded, so a fetched "decompression bomb"
     * cannot force a huge memory allocation.
     */
    private function withinMaxResolution(string $contents): bool
    {
        $resolution = ImageResolution::of($contents);

        return $resolution !== null
            && $resolution->pixels <= $this->imageValidator->getMaxResolution();
    }

    private function fulfillToken(User $user, #[\SensitiveParameter] RegistrationToken $token): void
    {
        $token->delete();

        if ($token->provider && $token->identifier) {
            $user->loginProviders()->create([
                'provider' => $token->provider,
                'identifier' => $token->identifier
            ]);
        }
    }
}
