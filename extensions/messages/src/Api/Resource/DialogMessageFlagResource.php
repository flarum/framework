<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Api\Resource;

use Carbon\Carbon;
use Exception;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\ErrorHandling\LogReporter;
use Flarum\Locale\TranslatorInterface;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageFlag;
use Flarum\Messages\DialogMessageFlag\Event\Created;
use Flarum\Messages\DialogMessageFlag\Event\Dismissed;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Tobyz\JsonApiServer\Context as OriginalContext;
use WeakMap;

/**
 * Those who read reports get the copy a report holds, never the conversation.
 *
 * @extends AbstractDatabaseResource<DialogMessageFlag>
 */
class DialogMessageFlagResource extends AbstractDatabaseResource
{
    /** @var WeakMap<DialogMessageFlag, true>|null */
    protected ?WeakMap $withContext = null;

    public function __construct(
        protected TranslatorInterface $translator,
        protected LogReporter $log,
        protected ExtensionManager $extensions,
    ) {
    }

    public function type(): string
    {
        return 'dialog-message-flags';
    }

    public function model(): string
    {
        return DialogMessageFlag::class;
    }

    public function query(OriginalContext $context): object
    {
        // One entry per message, its latest report, without the copies.
        if ($context->listing(self::class)) {
            $query = DialogMessageFlag::query()
                ->select(['id', 'dialog_message_id', 'user_id', 'reason', 'reason_detail', 'excerpt', 'created_at'])
                ->whereIn('id', fn (QueryBuilder $query) => $query->selectRaw('max(id)')->from('dialog_message_flags')->groupBy('dialog_message_id'));

            $this->scope($query, $context);

            return $query;
        }

        return parent::query($context);
    }

    public function scope(Builder $query, OriginalContext $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->authenticated(),
            Endpoint\Show::make()
                ->authenticated()
                ->defaultInclude(['user', 'author', 'reports', 'reports.user', 'snapshotUsers'])
                ->beforeSerialization(fn (Context $context, DialogMessageFlag $flag): DialogMessageFlag => $this->loadPeople($flag, $context->getActor())),
            Endpoint\Index::make()
                ->authenticated()
                ->defaultInclude(['user', 'author'])
                ->eagerLoad(['user.groups', 'author.groups'])
                ->defaultSort('-createdAt')
                ->paginate()
                // Flags' own marker: its dropdown lists both, and opening it loads both.
                ->after(function (Context $context, $data) {
                    $actor = $context->getActor();

                    if ($actor->hasPermission(DialogMessageFlag::VIEW_PERMISSION)) {
                        $now = Carbon::now();

                        $actor->newQuery()->whereKey($actor->id)->update(['read_flags_at' => $now]);
                        $actor->setAttribute('read_flags_at', $now)->syncOriginalAttribute('read_flags_at');
                    }

                    return $data;
                }),
            // Dismisses every report of the message.
            Endpoint\Delete::make()
                ->authenticated(),
        ];
    }

    public function fields(): array
    {
        return [
            // Before `reason`: when both are missing, the form focuses the field of the first error.
            Schema\Str::make('reasonDetail')
                ->writableOnCreate()
                ->nullable()
                ->maxLength(5000)
                ->requiredOnCreateWithout(['reason'])
                ->validationMessages([
                    'reasonDetail.required_without' => $this->translator->trans('flarum-flags.forum.flag_post.reason_missing_message'),
                ]),
            Schema\Str::make('reason')
                ->writableOnCreate()
                ->nullable()
                ->maxLength(255)
                ->requiredOnCreateWithout(['reasonDetail'])
                ->validationMessages([
                    'reason.required_without' => $this->translator->trans('flarum-flags.forum.flag_post.reason_missing_message'),
                ]),
            Schema\Boolean::make('includeContext')
                ->description('Write-only: share the messages around the reported one with moderators.')
                ->writableOnCreate()
                ->hidden()
                ->set(function (DialogMessageFlag $flag, ?bool $value): void {
                    if ($value) {
                        $this->withContext ??= new WeakMap();
                        $this->withContext[$flag] = true;
                    }
                }),
            Schema\DateTime::make('createdAt'),
            Schema\Str::make('excerpt')
                ->description('The reported message, as plain text, shortened.'),
            Schema\Arr::make('messages')
                ->description('The copy the report holds: the reported message, and the messages around it if the reporter shared them, oldest first.')
                ->visible(fn (DialogMessageFlag $flag, Context $context): bool => ! $context->listing(self::class))
                ->get(fn (DialogMessageFlag $flag) => $flag->snapshot['messages'] ?? []),

            Schema\Relationship\ToOne::make('message')
                ->type('dialog-messages')
                ->writableOnCreate()
                ->requiredOnCreate()
                ->set(function (DialogMessageFlag $flag, ?DialogMessage $message, Context $context): void {
                    // The message was found among those the reporter can see.
                    if (! $message || ! $context->getActor()->can('flag', $message)) {
                        throw new PermissionDeniedException();
                    }

                    $flag->dialog_message_id = $message->id;
                    $flag->setRelation('message', $message);
                }),
            Schema\Relationship\ToOne::make('user')
                ->description('Who reported the message.')
                ->type('users')
                ->includable(),
            Schema\Relationship\ToOne::make('author')
                ->description('Who wrote the reported message.')
                ->type('users')
                ->includable(),
            Schema\Relationship\ToMany::make('reports')
                ->description('Every open report of the same message, this one among them.')
                ->type('dialog-message-flags')
                ->includable()
                ->visible(fn (DialogMessageFlag $flag, Context $context): bool => $context->showing(self::class))
                ->get(fn (DialogMessageFlag $flag, Context $context) => $this->loadPeople($flag, $context->getActor())->getRelation('reports')->all()),
            Schema\Relationship\ToMany::make('snapshotUsers')
                ->description('Who wrote the messages in the copies the reports of the message hold.')
                ->type('users')
                ->includable()
                ->visible(fn (DialogMessageFlag $flag, Context $context): bool => $context->showing(self::class))
                ->get(fn (DialogMessageFlag $flag, Context $context) => $this->loadPeople($flag, $context->getActor())->getRelation('snapshotUsers')->all()),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('createdAt'),
        ];
    }

    public function creating(object $model, OriginalContext $context): ?object
    {
        $model->user_id = $context->getActor()->id;

        // Reporting a message again replaces the earlier report with this one.
        DialogMessageFlag::query()->where('dialog_message_id', $model->dialog_message_id)->where('user_id', $model->user_id)->delete();

        $messages = $this->snapshot($model->message, isset($this->withContext[$model]), $context);
        $reported = Arr::first($messages, fn (array $item) => $item['reported']);

        $model->snapshot = ['messages' => $messages];
        $model->excerpt = Str::limit($this->plain($reported['contentHtml'] ?? ''), 200);

        return parent::creating($model, $context);
    }

    public function created(object $model, OriginalContext $context): ?object
    {
        $message = $model->message;

        $this->events->dispatch(new Created($model->id, $model->dialog_message_id, $message?->dialog_id, $message?->user_id, $context->getActor()));

        return parent::created($model, $context);
    }

    public function delete(object $model, OriginalContext $context): void
    {
        $message = $model->message;
        // Read outside the transaction, which would otherwise not see a member
        // who leaves while it waits for the conversation's lock.
        $dialog = $message?->dialog;

        // Together, and before anyone is told: once its last report is gone,
        // nothing comes back for a conversation nobody is in any more.
        $count = $model->getConnection()->transaction(function () use ($model, $dialog): int {
            $count = DialogMessageFlag::query()->where('dialog_message_id', $model->dialog_message_id)->delete();
            $dialog?->deleteIfDeserted();

            return $count;
        });

        if ($count) {
            $this->events->dispatch(new Dismissed($model->dialog_message_id, $message?->dialog_id, $message?->user_id, $count, $context->getActor()));
        }
    }

    /**
     * Rendered for the reporter, as they read them.
     *
     * @return list<array<string, mixed>>
     */
    protected function snapshot(DialogMessage $message, bool $withContext, OriginalContext $context): array
    {
        $messages = new Collection([$message]);

        if ($withContext) {
            $around = fn (string $operator, string $direction) => DialogMessage::query()
                ->where('dialog_id', $message->dialog_id)
                ->where('type', DialogMessage::COMMENT)
                ->whereNull('hidden_at')
                ->where('number', $operator, $message->number)
                ->orderBy('number', $direction)
                ->limit(DialogMessageFlag::CONTEXT)
                ->get();

            $messages = $around('<', 'desc')->reverse()->concat($messages)->concat($around('>', 'asc'));
        }

        $this->loadMentions($messages, $context);

        return $messages->map(fn (DialogMessage $item): array => [
            'id' => $item->id,
            'number' => $item->number,
            'userId' => $item->user_id,
            'createdAt' => $item->created_at->toIso8601String(),
            'editedAt' => $item->edited_at?->toIso8601String(),
            'contentHtml' => $this->render($item, $context),
            'reported' => $item->id === $message->id,
        ])->values()->all();
    }

    /** What the mentions formatter would otherwise look up one message at a time. */
    protected function loadMentions(Collection $messages, OriginalContext $context): void
    {
        if (! $this->extensions->isEnabled('flarum-mentions')) {
            return;
        }

        $relations = [
            'mentionsUsers',
            'mentionsGroups',
            'mentionsPosts' => fn (Relation $query) => $query->whereVisibleTo($context->getActor())->with(['user', 'discussion']),
        ];

        if ($this->extensions->isEnabled('flarum-tags')) {
            $relations[] = 'mentionsTags';
        }

        $messages->loadMissing($relations);
    }

    protected function render(DialogMessage $message, OriginalContext $context): string
    {
        try {
            return $message->formatContent($context->request);
        } catch (Exception $e) {
            $this->log->report($e);

            return $this->translator->trans('core.lib.error.render_failed_message');
        }
    }

    /** Only people the reader may see: a report never reveals anyone else. */
    protected function loadPeople(DialogMessageFlag $flag, User $actor): DialogMessageFlag
    {
        if ($flag->relationLoaded('reports')) {
            return $flag;
        }

        $reports = DialogMessageFlag::query()
            ->where('dialog_message_id', $flag->dialog_message_id)
            ->orderBy('created_at')
            ->get();
        $authorId = DialogMessage::query()->whereKey($flag->dialog_message_id)->value('user_id');
        $copied = $reports->flatMap(fn (DialogMessageFlag $report): array => array_column($report->snapshot['messages'] ?? [], 'userId'))->filter()->unique()->all();

        $users = User::query()
            ->whereVisibleTo($actor)
            ->with('groups')
            ->whereIn('id', array_unique([$flag->user_id, $authorId, ...$reports->pluck('user_id'), ...$copied]))
            ->get()
            ->keyBy('id');

        $reports->each(fn (DialogMessageFlag $report) => $report->setRelation('user', $users->get($report->user_id)));

        return $flag
            ->setRelation('user', $users->get($flag->user_id))
            ->setRelation('author', $authorId ? $users->get($authorId) : null)
            ->setRelation('reports', $reports)
            ->setRelation('snapshotUsers', $users->only($copied)->values());
    }

    protected function plain(string $html): string
    {
        // strip_tags keeps what scripts say, and BBCode's code blocks bring one.
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html) ?? '';
        // BBCode puts nothing between blocks, which would run their words together.
        $html = preg_replace('#<(br|/?(p|li|ul|ol|div|blockquote|pre|h[1-6]|tr|td|th))\b[^>]*>#i', ' $0', $html) ?? '';

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) ?? '');
    }
}
