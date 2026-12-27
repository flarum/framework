<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Audit;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

/**
 * @property int $id
 * @property int|null $actor_id
 * @property string $client
 * @property string|null $ip_address
 * @property string|null $ip_hex
 * @property string $action
 * @property array|null $payload
 * @property Carbon $created_at
 * @property-read int|null $discussion_id
 * @property-read int|null $new_discussion_id
 * @property-read int|null $post_id
 * @property-read int|null $tag_id
 * @property-read int|null $user_id
 * @property-read User|null $actor
 * @property-read Discussion|null $discussion
 * @property-read Discussion|null $newDiscussion
 * @property-read Post|null $post
 * @property-read User|null $user
 */
class AuditLog extends AbstractModel
{
    use ScopeVisibilityTrait;

    protected $table = 'audit_log';

    public $timestamps = false;

    protected $casts = [
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    /**
     * Keep `ip_hex`, which the `ip:` filter range-searches, in step with every
     * write of `ip_address`.
     */
    protected function ipAddress(): Attribute
    {
        return Attribute::set(fn (?string $value): array => [
            'ip_address' => $value,
            'ip_hex' => IpRange::normalise($value),
        ]);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // The relations below are keyed by the IDs in the payload. They aren't limited
    // to what anyone may see: the API resource applies that when it loads them.

    public function discussion(): BelongsTo
    {
        return $this->belongsTo(Discussion::class, 'discussion_id');
    }

    public function newDiscussion(): BelongsTo
    {
        return $this->belongsTo(Discussion::class, 'new_discussion_id');
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    protected function discussionId(): Attribute
    {
        return Attribute::get(fn (): mixed => $this->fromPayload('discussion_id'));
    }

    protected function newDiscussionId(): Attribute
    {
        return Attribute::get(fn (): mixed => $this->fromPayload('new_discussion_id'));
    }

    protected function postId(): Attribute
    {
        return Attribute::get(fn (): mixed => $this->fromPayload('post_id'));
    }

    /**
     * The key of the `tag` relation, which flarum/tags adds.
     */
    protected function tagId(): Attribute
    {
        return Attribute::get(fn (): mixed => $this->fromPayload('tag_id'));
    }

    protected function userId(): Attribute
    {
        return Attribute::get(fn (): mixed => $this->fromPayload('user_id'));
    }

    private function fromPayload(string $key): mixed
    {
        return Arr::get($this->payload, $key);
    }
}
