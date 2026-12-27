<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Sticky\Api;

use Closure;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use s9e\TextFormatter\Utils;

/**
 * The users, posts and groups mentioned in a list's excerpts, looked up
 * together for the whole list. Posts and groups the actor can't see are null,
 * like deleted ones.
 *
 * @internal
 */
class ExcerptMentions
{
    /**
     * @var Discussion[]
     */
    private array $discussions = [];

    /**
     * @var array<string, array<int, Model|null>> by tag name and mentioned ID
     */
    private array $models = [];

    public function __construct(
        private readonly User $actor
    ) {
    }

    public function add(Discussion $discussion): void
    {
        $this->discussions[] = $discussion;
    }

    public function user(int $id): ?User
    {
        /** @var User|null */
        return $this->find('USERMENTION', $id, fn () => User::query());
    }

    public function post(int $id): ?Post
    {
        /** @var Post|null */
        return $this->find('POSTMENTION', $id, fn () => Post::query()
            ->select(['id', 'type', 'user_id'])
            ->whereVisibleTo($this->actor)
            ->with('user'));
    }

    public function group(int $id): ?Group
    {
        /** @var Group|null */
        return $this->find('GROUPMENTION', $id, fn () => Group::query()->whereVisibleTo($this->actor));
    }

    /**
     * @param Closure(): Builder $query only called when there is something to look up
     */
    private function find(string $tagName, int $id, Closure $query): ?Model
    {
        $known = $this->models[$tagName] ?? [];

        if (! array_key_exists($id, $known)) {
            // Some rows' first posts may be loaded only after the first lookup,
            // so an ID that was not part of it is looked up rather than hidden.
            $ids = array_diff([$id, ...$this->mentionedIds($tagName)], array_keys($known));
            $found = $query()->whereIn('id', $ids)->get()->keyBy('id');

            foreach ($ids as $lookedUpId) {
                $this->models[$tagName][$lookedUpId] = $found->get($lookedUpId);
            }
        }

        return $this->models[$tagName][$id];
    }

    /**
     * @return int[]
     */
    private function mentionedIds(string $tagName): array
    {
        $ids = [];

        foreach ($this->discussions as $discussion) {
            $post = $discussion->relationLoaded('firstPost') ? $discussion->getRelation('firstPost') : null;

            if ($post instanceof CommentPost && $post->parsed_content) {
                foreach (Utils::getAttributeValues($post->parsed_content, $tagName, 'id') as $id) {
                    $ids[] = (int) $id;
                }
            }
        }

        return array_unique($ids);
    }
}
