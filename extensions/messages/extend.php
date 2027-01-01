<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Audit\Extend\Audit as AuditExtend;
use Flarum\Extend;
use Flarum\Extension\ExtensionManager;
use Flarum\Gdpr\Extend\UserData as GdprUserData;
use Flarum\Messages\Http\Middleware\PopulateDialogWithActor;
use Flarum\Realtime\Extend\Realtime as RealtimeExtend;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Statistics\Extend\Statistics as StatisticsExtend;
use Flarum\User\User;
use Illuminate\Mail\Events\MessageSending;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less')
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->route('/messages', 'messages')
        ->route('/messages/compose', 'messages.compose')
        ->route('/messages/dialog/{id:\d+}[/{near:\d+}]', 'messages.dialog'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\View())->namespace('flarum-messages', __DIR__.'/views'),

    (new Extend\Settings())
        ->default(RecipientLimit::SETTING, RecipientLimit::DEFAULT)
        ->default(GroupNames::SETTING, false)
        ->default(RecipientGroups::SETTING, '[]')
        ->default(ReadReceipts::AFTER_SETTING, 0)
        ->default(Access\DialogMessagePolicy::EDIT_OWN, 'reply')
        ->default(Access\DialogMessagePolicy::DELETE_OWN, 'reply')
        ->serializeToForum('messagesMaxRecipients', RecipientLimit::SETTING, RecipientLimit::clamp(...)),

    (new Extend\Model(User::class))
        ->belongsToMany('dialogs', Dialog::class, 'dialog_user')
        ->hasMany('dialogMessages', DialogMessage::class, 'user_id')
        ->cast('marked_all_dialogs_read_id', 'integer'),

    (new Extend\User())
        ->registerPreference(ReadReceipts::PREFERENCE, 'boolval', true)
        ->registerPreference(NewRecipients::REFUSE_PREFERENCE, 'boolval', false),

    (new Extend\ModelVisibility(Dialog::class))
        ->scope(Access\ScopeDialogVisibility::class),

    (new Extend\ModelVisibility(DialogMessage::class))
        ->scope(Access\ScopeDialogMessageVisibility::class),

    (new Extend\Policy())
        ->modelPolicy(Dialog::class, Access\DialogPolicy::class)
        ->modelPolicy(DialogMessage::class, Access\DialogMessagePolicy::class)
        ->modelPolicy(User::class, Access\UserPolicy::class)
        ->globalPolicy(Access\GlobalPolicy::class),

    new Extend\ApiResource(Api\Resource\DialogResource::class),

    new Extend\ApiResource(Api\Resource\DialogMessageResource::class),

    (new Extend\ApiResource(Resource\GroupResource::class))
        ->fields(Api\GroupResourceFields::class),

    (new Extend\ApiResource(Resource\UserResource::class))
        ->fields(Api\UserResourceFields::class),

    (new Extend\ThrottleApi())
        ->set('messageTimeout', DialogMessageThrottler::class),

    (new Extend\Middleware('api'))
        ->add(PopulateDialogWithActor::class),

    (new Extend\SearchDriver(DatabaseSearchDriver::class))
        ->addSearcher(Dialog::class, Search\DialogSearcher::class)
        ->addSearcher(DialogMessage::class, Search\DialogMessageSearcher::class)
        ->setFulltext(Search\DialogMessageSearcher::class, Search\FulltextFilter::class)
        ->addFilter(Search\DialogMessageSearcher::class, DialogMessage\Filter\DialogFilter::class)
        ->addFilter(Search\DialogMessageSearcher::class, DialogMessage\Filter\IdFilter::class)
        ->addFilter(Search\DialogSearcher::class, Dialog\Filter\UnreadFilter::class),

    (new Extend\ServiceProvider())
        ->register(DialogServiceProvider::class),

    (new Extend\Notification())
        ->type(Notification\MessageReceivedBlueprint::class, ['email']),

    (new Extend\Event())
        ->listen(MessageSending::class, Listener\CheckMessageEmailAccess::class)
        // Before the emails: on the sync queue, a query that fails while sending
        // them fails the request. Not a subscriber: those are registered after
        // every listener.
        ->listen(DialogMessage\Event\Created::class, [Listener\RecordSending::class, 'whenMessageCreated'])
        ->listen(Dialog\Event\MembersAdded::class, [Listener\RecordSending::class, 'whenMembersAdded'])
        ->listen(DialogMessage\Event\Created::class, Listener\SendNotificationWhenMessageSent::class)
        ->listen(DialogMessage\Event\Created::class, Listener\UpdateMentionsMetadataWhenVisible::class)
        ->listen(DialogMessage\Event\Revised::class, Listener\UpdateMentionsMetadataWhenVisible::class)
        ->subscribe(Listener\HideNotificationsWhenMessageHidden::class),

    (new Extend\Conditional())
        // The mention relationships, on by default only where their resources
        // exist. A default include the API can't resolve fails the whole request.
        ->whenExtensionEnabled('flarum-mentions', fn (): array => [
            (new Extend\ApiResource(Api\Resource\DialogMessageResource::class))
                ->endpoint([Endpoint\Show::class, Endpoint\Index::class], fn (Endpoint\Show|Endpoint\Index $endpoint) => $endpoint
                    ->addDefaultInclude(['mentionsUsers', 'mentionsPosts', 'mentionsGroups'])),
        ])
        ->when(fn (ExtensionManager $extensions): bool => $extensions->isEnabled('flarum-mentions') && $extensions->isEnabled('flarum-tags'), fn (): array => [
            (new Extend\ApiResource(Api\Resource\DialogMessageResource::class))
                ->endpoint([Endpoint\Show::class, Endpoint\Index::class], fn (Endpoint\Show|Endpoint\Index $endpoint) => $endpoint
                    ->addDefaultInclude(['mentionsTags'])),
        ])
        // Members can like what's said in their conversations, under the
        // rules for liking posts.
        ->whenExtensionEnabled('flarum-likes', fn (): array => [
            (new Extend\ApiResource(Api\Resource\DialogMessageResource::class))
                ->fields(Api\DialogMessageLikeFields::class)
                ->endpoints(Api\DialogMessageLikeEndpoints::class)
                // Whether a member may like a message turns on whether they may
                // reply in its conversation, which reads its members' groups.
                ->endpoint([Endpoint\Show::class, Endpoint\Index::class], fn (Endpoint\Show|Endpoint\Index $endpoint) => $endpoint
                    ->addDefaultInclude(['likes'])
                    ->eagerLoad(['dialog.directMembers.groups'])),

            (new Extend\ThrottleApi())
                ->set('messageLikeTimeout', Api\DialogMessageLikeThrottler::class),

            (new Extend\Notification())
                ->type(Notification\MessageLikedBlueprint::class, ['alert']),

            (new Extend\ApiResource(Resource\NotificationResource::class))
                ->endpoint([Endpoint\Show::class, Endpoint\Index::class], fn (Endpoint\Show|Endpoint\Index $endpoint) => $endpoint
                    ->beforeSerialization(fn (Context $context, mixed $data) => resolve(Api\LoadLikedMessageSubjects::class)($context, $data))),

            (new Extend\Event())
                ->subscribe(Listener\SendNotificationWhenMessageLiked::class),
        ])
        // Members report messages to moderators, who read the report's copy:
        // reports never let anyone into a conversation.
        ->whenExtensionEnabled('flarum-flags', fn (): array => [
            new Extend\ApiResource(Api\Resource\DialogMessageFlagResource::class),

            (new Extend\ApiResource(Api\Resource\DialogMessageResource::class))
                ->fields(Api\DialogMessageFlagFields::message(...)),

            (new Extend\ApiResource(Resource\ForumResource::class))
                ->fields(Api\DialogMessageFlagFields::forum(...)),

            (new Extend\ApiResource(Resource\UserResource::class))
                ->fields(Api\DialogMessageFlagFields::user(...)),

            (new Extend\ModelVisibility(DialogMessageFlag::class))
                ->scope(Access\ScopeDialogMessageFlagVisibility::class),
        ])
        ->when(fn (ExtensionManager $extensions): bool => $extensions->isEnabled('flarum-flags') && $extensions->isEnabled('flarum-realtime'), fn (): array => [
            (new RealtimeExtend())
                ->broadcastToUsers(
                    [DialogMessageFlag\Event\Created::class, DialogMessageFlag\Event\Dismissed::class],
                    MessageFlagCounts::signals(...),
                ),
        ])
        // Messages are personal data: exported with the member, addresses removed
        // when they are anonymised, gone when they are erased.
        ->whenExtensionEnabled('flarum-gdpr', fn (): array => [
            (new GdprUserData())
                ->addType(Data\Messages::class),
        ])
        ->whenExtensionEnabled('flarum-realtime', fn (): array => [
            (new RealtimeExtend())
                ->broadcastDialogEvent(
                    DialogMessage\Event\Created::class,
                    fn ($event) => $event->message,
                )
                // Raised only with flarum/likes enabled.
                ->broadcastDialogEvent(
                    [DialogMessage\Event\Liked::class, DialogMessage\Event\Unliked::class],
                    fn ($event) => $event->message,
                )
                // Edited, deleted and restored: each member gets the message as
                // they may now see it.
                ->broadcastDialogEvent(
                    [DialogMessage\Event\Revised::class, DialogMessage\Event\Hidden::class, DialogMessage\Event\Restored::class],
                    fn ($event) => $event->message,
                )
                // Deleted for good: there is nothing left to send but which it was.
                ->broadcastDialogRemoval(
                    DialogMessage\Event\Deleted::class,
                    fn (DialogMessage\Event\Deleted $event): array => [
                        'id' => $event->message->id,
                        'dialogId' => $event->dialogId,
                        'dialogDeleted' => $event->dialogDeleted,
                        'userIds' => $event->memberIds,
                    ],
                )
                ->broadcastToUsers(
                    Dialog\Event\UserRead::class,
                    fn (Dialog\Event\UserRead $event) => resolve(ReadReceipts::class)->signals($event),
                )
                ->registerModelEndpoint(DialogMessage::class, 'dialog-messages')
                ->registerModelEndpoint(Dialog::class, 'dialogs'),
        ])
        ->whenExtensionEnabled('flarum-audit', fn (): array => [
            (new AuditExtend())
                ->group('flarum-messages')
                ->using(new AuditIntegration()),
        ])
        // How much private messaging there is: conversations started, and the
        // replies that continue them.
        ->whenExtensionEnabled('flarum-statistics', fn (): array => [
            (new StatisticsExtend())
                ->entity('dialogs', fn () => Dialog::query(), 'created_at')
                ->entity('dialog_replies', fn () => DialogMessage::query()->where('number', '>', 1)->where('type', DialogMessage::COMMENT), 'created_at'),
        ]),
];
