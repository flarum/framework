<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Audit\Api\Resource;

use Flarum\Api\Context as FlarumContext;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Audit\AuditLog;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Tobyz\JsonApiServer\Context;

/**
 * @extends AbstractDatabaseResource<AuditLog>
 */
class AuditLogResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'audit';
    }

    public function model(): string
    {
        return AuditLog::class;
    }

    public function scope(Builder $query, Context $context): void
    {
        // AuditSearcher::getQuery() limits which entries are listed, and there are
        // no other endpoints. The records they refer to are scoped by their own resources.
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->paginate(24, 50)
                ->defaultSort('-createdAt')
                ->addDefaultInclude([
                    'actor',
                    'discussion',
                    'newDiscussion',
                    'post',
                    'post.discussion',
                    'post.user',
                    'user',
                ])
                // Read by the permission and read state fields of the included records.
                ->eagerLoadWhenIncluded([
                    'actor' => ['actor.groups'],
                    'user' => ['user.groups'],
                    'post.user' => ['post.user.groups'],
                    'discussion' => ['discussion.state'],
                    'newDiscussion' => ['newDiscussion.state'],
                    'post' => ['post.discussion.state'],
                ]),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('createdAt'),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Integer::make('actorId')
                ->property('actor_id')
                ->nullable(),
            Schema\Str::make('client'),
            Schema\Str::make('ipAddress')
                ->nullable()
                ->get(fn (AuditLog $log, FlarumContext $context): ?string => $this->ipAddress($log, $context)),
            Schema\Str::make('action'),
            Schema\Arr::make('payload'),
            Schema\DateTime::make('createdAt')
                ->property('created_at'),

            // No get() on these: only a relation loaded by the adapter is limited
            // to what the actor may see, and loaded for all the entries at once.
            Schema\Relationship\ToOne::make('actor')
                ->type('users')
                ->includable(),
            Schema\Relationship\ToOne::make('discussion')
                ->type('discussions')
                ->includable(),
            Schema\Relationship\ToOne::make('newDiscussion')
                ->type('discussions')
                ->includable(),
            Schema\Relationship\ToOne::make('post')
                ->type('posts')
                ->includable(),
            Schema\Relationship\ToOne::make('user')
                ->type('users')
                ->includable(),
            // The `tag` relationship is added by flarum/tags.
        ];
    }

    protected function ipAddress(AuditLog $log, FlarumContext $context): ?string
    {
        $actor = $context->getActor();

        if (! $actor->hasPermission('flarum-audit.view')) {
            /** @var SettingsRepositoryInterface $settings */
            $settings = resolve(SettingsRepositoryInterface::class);

            if (! $settings->get('flarum-audit.limitedIpAddress')) {
                return null;
            }
        }

        return $log->ip_address;
    }
}
