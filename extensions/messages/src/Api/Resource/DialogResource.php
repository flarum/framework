<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Bus\Dispatcher;
use Flarum\Group\Group;
use Flarum\Locale\Translator;
use Flarum\Messages\Access\DialogPolicy;
use Flarum\Messages\Access\MessagingPermission;
use Flarum\Messages\Api\LoadNoticeSubjects;
use Flarum\Messages\Command\AddDialogMembers;
use Flarum\Messages\Command\LeaveDialog;
use Flarum\Messages\Command\ReadDialog;
use Flarum\Messages\Command\RemoveDialogMembers;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogEventMessages;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\GroupNames;
use Flarum\Messages\ReadReceipts;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;
use Tobyz\JsonApiServer\Context as OriginalContext;

/**
 * @extends Resource\AbstractDatabaseResource<Dialog>
 */
class DialogResource extends Resource\AbstractDatabaseResource
{
    /** Members named in a group's title before the rest are counted. */
    protected const TITLE_NAMES = 3;

    public function __construct(
        protected Translator $translator,
        protected Dispatcher $bus,
        protected GroupNames $names,
        protected DialogEventMessages $eventMessages,
        protected ReadReceipts $receipts,
    ) {
    }

    public function type(): string
    {
        return 'dialogs';
    }

    public function model(): string
    {
        return Dialog::class;
    }

    public function scope(Builder $query, OriginalContext $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Show::make()
                ->authenticated()
                ->eagerLoad(['state', 'users.groups', 'directMembers.groups', 'groups'])
                ->beforeSerialization(LoadNoticeSubjects::forDialogs(...)),
            Endpoint\Update::make()
                ->authenticated()
                ->eagerLoad(['state', 'users.groups', 'directMembers.groups', 'groups'])
                ->beforeSerialization(LoadNoticeSubjects::forDialogs(...)),
            Endpoint\Endpoint::make('read')
                ->route('POST', '/read')
                ->authenticated()
                ->action(function (Context $context): void {
                    // Only the member's own conversations: the column is in their GDPR export.
                    $actor = $context->getActor();
                    $latest = (int) Dialog::whereVisibleTo($actor)->max('last_message_id');

                    User::query()
                        ->whereKey($actor->id)
                        ->where('marked_all_dialogs_read_id', '<', $latest)
                        ->update(['marked_all_dialogs_read_id' => $latest]);
                })
                ->response(fn (): EmptyResponse => new EmptyResponse(204)),
            Endpoint\Endpoint::make('leave')
                ->route('POST', '/{id}/leave')
                ->authenticated()
                ->can('leave')
                ->action(function (Context $context): void {
                    $this->bus->dispatch(
                        new LeaveDialog((int) $context->modelId, $context->getActor())
                    );
                })
                ->response(fn (): EmptyResponse => new EmptyResponse(204)),
            // Bring people or recipient Groups into a group, or take them out:
            // `{"data": {"attributes": {"users": [{id}], "groups": [{id}]}}}`.
            Endpoint\Endpoint::make('addMembers')
                ->route('POST', '/{id}/add-members')
                ->authenticated()
                ->defaultInclude(['users', 'groups'])
                ->action(fn (Context $context): Dialog => $this->changeMembers(AddDialogMembers::class, $context)),
            Endpoint\Endpoint::make('removeMembers')
                ->route('POST', '/{id}/remove-members')
                ->authenticated()
                ->defaultInclude(['users', 'groups'])
                ->action(fn (Context $context): Dialog => $this->changeMembers(RemoveDialogMembers::class, $context)),
            Endpoint\Index::make()
                ->authenticated()
                ->defaultSort('-lastMessageAt')
                ->paginate()
                ->eagerLoad(['users.groups', 'directMembers.groups', 'state', 'groups'])
                // Before LoadNoticeSubjects, whose loadMissing() would leave each
                // message's dialog unset for its permission fields to fetch again.
                // Serialising a user reads their groups.
                ->eagerLoadWhenIncluded(['lastMessage' => ['lastMessage'], 'lastMessage.user' => ['lastMessage.user.groups']])
                ->beforeSerialization(LoadNoticeSubjects::forDialogs(...)),
        ];
    }

    public function fields(): array
    {
        return [

            Schema\Str::make('title')
                ->description('Generated from the other member\'s display name.')
                ->get(function (Dialog $dialog, Context $context) {
                    if ($dialog->isGroup()) {
                        return $this->names->of($dialog) ?? $this->groupTitle($dialog, $context->getActor());
                    }

                    // The other member may have left the forum since.
                    return $this->translator->trans('flarum-messages.lib.dialog.title', [
                        '{username}' => $dialog->recipient($context->getActor())->display_name
                            ?? $this->translator->trans('core.lib.username.deleted_text'),
                    ]);
                }),
            // What members have named a group, where the forum allows it.
            Schema\Str::make('name')
                ->nullable()
                ->maxLength(GroupNames::MAX_LENGTH)
                ->get(fn (Dialog $dialog): ?string => $this->names->of($dialog))
                ->writable(fn (Dialog $dialog, Context $context): bool => $context->updating() && $this->canRename($dialog, $context))
                ->set(function (Dialog $dialog, ?string $value, Context $context): void {
                    $name = trim((string) $value) ?: null;

                    if ($name === $dialog->name) {
                        return;
                    }

                    $dialog->name = $name;

                    // The group is told who named it, and what.
                    $dialog->afterSave(function (Dialog $dialog) use ($name, $context): void {
                        $notice = $this->eventMessages->post($dialog, $context->getActor(), DialogMessage::RENAMED, ['name' => $name]);

                        $this->events->dispatch(new DialogMessage\Event\Created($notice));
                    });
                }),
            Schema\Boolean::make('canRename')
                ->visible(fn (Dialog $dialog, Context $context): bool => $context->collection instanceof self)
                ->get(fn (Dialog $dialog, Context $context): bool => $this->canRename($dialog, $context)),
            Schema\Boolean::make('canAddMembers')
                ->visible(fn (Dialog $dialog, Context $context): bool => $context->collection instanceof self)
                ->get(fn (Dialog $dialog, Context $context): bool => $this->allows('addMembers', $dialog, $context)),
            Schema\Boolean::make('canRemoveMembers')
                ->visible(fn (Dialog $dialog, Context $context): bool => $context->collection instanceof self)
                ->get(fn (Dialog $dialog, Context $context): bool => $this->allows('removeMembers', $dialog, $context)),
            Schema\Boolean::make('canRemoveAdministrators')
                ->visible(fn (Dialog $dialog, Context $context): bool => $context->collection instanceof self && $this->allows('removeMembers', $dialog, $context))
                ->get(fn (Dialog $dialog, Context $context): bool => MessagingPermission::canRemoveAdministrators($context->getActor())),
            Schema\Str::make('type')
                ->description('The dialog type. direct is a conversation between members.')
                ->minLength(3)
                ->maxLength(255)
                ->in(Dialog::$types),
            Schema\DateTime::make('lastMessageAt'),
            Schema\DateTime::make('createdAt'),

            Schema\Integer::make('unreadCount')
                ->description('Number of messages you have not read.')
                ->countRelation('messages', function (Builder $query, Context $context): void {
                    // Only what members wrote: a notice is nothing to read.
                    $query->leftJoin('dialog_user', function ($join) use ($context): void {
                        $join->on('dialog_messages.dialog_id', '=', 'dialog_user.dialog_id')
                            ->where('dialog_user.user_id', $context->getActor()->id);
                    })->where('dialog_messages.type', DialogMessage::COMMENT)
                        ->where('dialog_messages.id', '>', (int) $context->getActor()->marked_all_dialogs_read_id)
                        ->where(function ($query): void {
                            $query->whereNull('dialog_user.id')
                                ->orWhereColumn('dialog_messages.id', '>', 'dialog_user.last_read_message_id');
                        });
                }),
            Schema\DateTime::make('lastReadAt')
                ->visible(fn (Dialog $dialog): bool => $dialog->state !== null)
                ->get(function (Dialog $dialog) {
                    return $dialog->state->last_read_at;
                }),
            Schema\Integer::make('lastMessageId'),
            Schema\Arr::make('readReceipts')
                ->description('Who has read your messages: how many other members share read receipts, the last message sent before read receipts began, and the latest of your messages each member has read. Null when you do not share yours.')
                ->nullable()
                ->visible(fn (Dialog $dialog, Context $context): bool => $this->opensStream($dialog, $context))
                ->get(fn (Dialog $dialog, Context $context): ?array => $this->receipts->for($dialog, $context->getActor())),
            Schema\Boolean::make('anyoneCanReply')
                ->description('Whether members without messaging permission may reply.')
                ->get(fn (Dialog $dialog): bool => (bool) $dialog->anyone_can_reply),
            // Only where dialogs are what was asked for, whose endpoints load
            // the members' groups; a dialog included with each of its messages
            // would look them up every time.
            Schema\Boolean::make('canSendMessage')
                ->description('Whether you can send a message in this dialog.')
                ->visible(fn (Dialog $dialog, Context $context): bool => $context->collection instanceof self)
                ->get(fn (Dialog $dialog, Context $context): bool => $this->allows('sendMessage', $dialog, $context)),
            Schema\Integer::make('lastReadMessageId')
                ->description('ID of the last message you have read. Set it to mark the dialog as read up to that message.')
                ->get(function (Dialog $dialog) {
                    return $dialog->state->last_read_message_id ?? 0;
                })
                ->writableOnUpdate()
                ->set(function (Dialog $dialog, int $value, Context $context): void {
                    // No further than the last message: reading only ever moves
                    // forward, so a made-up id would hide every later message
                    // from the unread count for good.
                    $readId = min($value, (int) $dialog->last_message_id);

                    if ($readId > 0) {
                        $dialog->afterSave(function (Dialog $dialog) use ($readId, $context): void {
                            $this->bus->dispatch(
                                new ReadDialog($dialog->id, $context->getActor(), $readId)
                            );
                        });
                    }
                }),

            Schema\Relationship\ToMany::make('messages')
                ->type('dialog-messages'),
            Schema\Relationship\ToMany::make('groups')
                ->type('groups')
                ->get(fn (Dialog $dialog, Context $context) => $dialog->groups
                    ->filter(fn ($group): bool => ! $group->is_hidden || $context->getActor()->can('viewHiddenGroups'))->values()->all())
                ->withLinkage()
                ->includable(),
            // Readers in a recipient Group may be users the browser has never loaded.
            Schema\Relationship\ToMany::make('readers')
                ->description('Members who share read receipts and have read any of your messages.')
                ->type('users')
                ->includable()
                ->visible(fn (Dialog $dialog, Context $context): bool => $context->showing(self::class))
                ->get(function (Dialog $dialog, Context $context) {
                    $ids = array_column($this->receipts->for($dialog, $context->getActor())['readers'] ?? [], 'userId');

                    // Serialising a user reads their groups for those who may edit them.
                    return $ids !== [] ? User::query()->whereVisibleTo($context->getActor())->whereIn('id', $ids)->with('groups')->get()->all() : [];
                }),
            // Individually addressed members, not the members of recipient Groups.
            Schema\Relationship\ToMany::make('users')
                ->description('Individually addressed participants.')
                ->type('users')
                ->includable(),
            // Linked even when not included: the frontend reads these ids to
            // know where a conversation starts and ends.
            Schema\Relationship\ToOne::make('firstMessage')
                ->type('dialog-messages')
                ->withLinkage()
                ->includable(),
            Schema\Relationship\ToOne::make('lastMessage')
                ->type('dialog-messages')
                ->withLinkage()
                ->includable(),
            Schema\Relationship\ToOne::make('lastMessageUser')
                ->description('The author of the latest message.')
                ->type('users')
                ->includable(),
        ];
    }

    /** No policy can allow a name where there can't be one. */
    protected function canRename(Dialog $dialog, Context $context): bool
    {
        return $this->names->allowedFor($dialog) && $this->allows('rename', $dialog, $context);
    }

    /** Whether the policies allow it, in a dialog the endpoint has already found among the actor's. */
    protected function allows(string $ability, Dialog $dialog, Context $context): bool
    {
        $actor = $context->getActor();

        return DialogPolicy::whileVisible($actor, $dialog, fn (): bool => $actor->can($ability, $dialog));
    }

    /**
     * @param class-string<AddDialogMembers|RemoveDialogMembers> $command
     */
    protected function changeMembers(string $command, Context $context): Dialog
    {
        $this->bus->dispatch(
            new $command((int) $context->modelId, $context->getActor(), (array) ($context->body()['data']['attributes'] ?? []))
        );

        // As the Show endpoint loads it, but for directMembers: only groups get here.
        return Dialog::query()->with(['state', 'users.groups', 'groups'])->findOrFail($context->modelId);
    }

    /**
     * Whether this is the open conversation's first load of its messages, not
     * a further page or a refresh of held messages by ID.
     */
    protected function opensStream(Dialog $dialog, Context $context): bool
    {
        if (! $context->listing(DialogMessageResource::class)) {
            return false;
        }

        $query = $context->request->getQueryParams();
        $dialogId = Arr::get($query, 'filter.dialog');

        return is_scalar($dialogId) && (string) $dialogId === (string) $dialog->id
            && ! Arr::has($query, 'filter.id')
            && (Arr::has($query, 'page.near') || ! (int) Arr::get($query, 'page.offset', 0));
    }

    /**
     * The other members, up to three by name in alphabetical order, then how
     * many more: "bob, carol, dave +3".
     */
    protected function groupTitle(Dialog $dialog, User $actor): string
    {
        $names = $dialog->users
            ->reject(fn (User $user) => $user->is($actor))
            ->map(fn (User $user) => $user->display_name)
            ->concat($dialog->groups->filter(fn (Group $group): bool => ! $group->is_hidden || $actor->can('viewHiddenGroups'))
                ->map(function (Group $group): string {
                    $key = 'core.group.'.strtolower($group->name_plural);
                    $name = $this->translator->trans($key);

                    return $name === $key ? $group->name_plural : $name;
                }))
            ->sort(fn (string $a, string $b): int => strnatcasecmp($a, $b))
            ->values();

        if ($names->isEmpty()) {
            return $this->translator->trans('flarum-messages.lib.dialog.private_group_title');
        }

        return $this->translator->trans('flarum-messages.lib.dialog.group_title', [
            'names' => $names->take(self::TITLE_NAMES)->implode(', '),
            'others' => max(0, $names->count() - self::TITLE_NAMES),
        ]);
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('createdAt')
                ->ascendingAlias('oldest')
                ->descendingAlias('newest'),
            SortColumn::make('lastMessageAt')
                ->descendingAlias('latest'),
        ];
    }
}
