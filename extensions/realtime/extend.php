<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Realtime\Extend\Realtime as RealtimeExtender;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

return [
    (new Extend\ServiceProvider)
        ->register(WebsocketProvider::class),

    (new Extend\Console)
        ->command(Websocket\Console\HaltCommand::class)
        ->command(Websocket\Console\ServeCommand::class)
        ->command(Websocket\Console\InfoCommand::class),

    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/resources/less/forum.less')
        ->content(Content\ForumContent::class),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    new Extend\Locales(__DIR__.'/resources/locale'),

    (new Extend\Middleware('api'))
        ->add(Push\Middleware\RememberOriginSocket::class),

    (new Extend\Routes('api'))
        ->post('/websocket/auth', 'websocket.auth', Websocket\Api\AuthController::class),

    // Realtime's own channels, registered through the same extender an extension
    // would use. See Websocket\Api\DefaultChannels for what each one requires.
    // Channels are scoped to one object (`={id}`) unless marked `scoped: false`.
    (new RealtimeExtender())
        ->privateChannel('user', [Websocket\Api\DefaultChannels::class, 'user'])
        ->privateChannel('typing', [Websocket\Api\DefaultChannels::class, 'typing'])
        ->privateChannel('typingIdentified', [Websocket\Api\DefaultChannels::class, 'typingIdentified'])
        ->privateChannel('privateMessageTyping', [Websocket\Api\DefaultChannels::class, 'privateMessageTyping'])
        ->privateChannel('privateMessageTypingIdentified', [Websocket\Api\DefaultChannels::class, 'privateMessageTypingIdentified'])
        ->privateChannel('index-typing-tag', [Websocket\Api\DefaultChannels::class, 'indexTypingTag'])
        ->privateChannel('typing-activity', [Websocket\Api\DefaultChannels::class, 'typingActivity'], scoped: false)
        ->presenceChannel('online', [Websocket\Api\DefaultChannels::class, 'online'], scoped: false),

    (new Extend\ApiResource(Resource\ForumResource::class))
        ->fields(Websocket\Api\ForumAttributes::class),

    (new Extend\ApiResource(Resource\DiscussionResource::class))
        ->fields(fn (): array => [
            Schema\Boolean::make('canViewWhoTypes')
                ->get(function (Discussion $model, Context $context): bool {
                    $settings = resolve(SettingsRepositoryInterface::class);

                    return $settings->get('flarum-realtime.typing-indicator')
                        && $context->getActor()->can('flarum-realtime.view-who-types', $model);
                })
        ]),

    (new Extend\ApiResource(Resource\UserResource::class))
        ->fields(fn (): array => [
            Schema\Boolean::make('canViewWhoTypes')
                ->visible(fn (User $user, Context $context): bool => $context->getActor()->id === $user->id)
                ->get(function (User $model, Context $context): bool {
                    $settings = resolve(SettingsRepositoryInterface::class);

                    return $settings->get('flarum-realtime.typing-indicator')
                        && $context->getActor()->hasPermissionLike('flarum-realtime.view-who-types');
                }),

            // Whether to also subscribe to the channel that names users who are typing
            // while hiding their online status. The channel is authorized server-side
            // regardless (see DefaultChannels::typingIdentified); this only saves the
            // client a subscription it would be refused.
            Schema\Boolean::make('canViewHiddenTypers')
                ->visible(fn (User $user, Context $context): bool => $context->getActor()->id === $user->id)
                ->get(function (User $model, Context $context): bool {
                    $settings = resolve(SettingsRepositoryInterface::class);

                    return $settings->get('flarum-realtime.typing-indicator')
                        && $context->getActor()->hasPermission('user.viewLastSeenAt');
                }),

            // Whether the forum-wide typing feed will accept this user. Authorized
            // server-side regardless (DefaultChannels::typingActivity).
            Schema\Boolean::make('canViewAllTyping')
                ->visible(fn (User $user, Context $context): bool => $context->getActor()->id === $user->id)
                ->get(function (User $model, Context $context): bool {
                    $settings = resolve(SettingsRepositoryInterface::class);

                    return $settings->get('flarum-realtime.typing-indicator')
                        && $context->getActor()->hasPermission('flarum-realtime.view-all-typing');
                }),
        ]),

    (new Extend\Event)
        ->subscribe(Push\EventSubscriber::class)
        ->subscribe(Push\VisibilitySubscriber::class)
        ->subscribe(Push\OwnStateSubscriber::class)
        ->subscribe(Listener\TerminateRevokedConnections::class)
        ->listen(\Flarum\Notification\Event\Sent::class, Push\Listener\BroadcastNotifications::class)
        ->listen(\Flarum\Settings\Event\Saved::class, Listener\RestartServerOnSettingChange::class)
        ->listen(\Flarum\Settings\Event\Deserializing::class, Listener\RemoveAppSecretFromAdminPayload::class)
        ->listen(\Flarum\Foundation\Event\ClearingCache::class, Listener\RestartServerOnCacheClear::class)
        ->listen(\Flarum\Frontend\Event\AssetsRecompiled::class, Listener\BroadcastAssetsRevision::class),

    (new Extend\Notification)
        ->driver('realtime', Push\NotificationDriver::class),

    // Only while Tags is enabled: an include the API doesn't know fails the
    // whole request, and every post would fail to load.
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-tags', fn (): array => [
            (new Extend\ApiResource(Resource\PostResource::class))
                ->endpoint('show', fn (Endpoint\Show $endpoint) => $endpoint->addDefaultInclude(['discussion.tags'])),
        ]),

    (new Extend\Settings())
        // In seconds. Defaults to 10 seconds.
        ->default('flarum-realtime.release-discussion-updates-interval', 10)
        ->default('flarum-realtime.typing-indicator', true)
        ->default('flarum-realtime.index-typing-indicator', true)
        ->default('flarum-realtime.index-typing-indicator-restricted', false)
        ->default('flarum-realtime.release-discussion-updates', true)
        ->default('flarum-realtime.notification-toast-dismiss-after', 10)
        ->serializeToForum('flarum-realtime.release-discussion-updates-interval', 'flarum-realtime.release-discussion-updates-interval', 'intval')
        ->serializeToForum('flarum-realtime.notification-toast-dismiss-after', 'flarum-realtime.notification-toast-dismiss-after', 'intval'),

    // Disables csrf checks on auth, would time out after being inactive for 60 minutes.
    (new Extend\Csrf())
        ->exemptRoute('websocket.auth'),

    (new Extend\User())
        ->registerPreference('flarum-realtime.typing-indicator-full', 'boolVal', true),

];
