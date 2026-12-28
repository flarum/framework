<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Flags\Access;

use Flarum\Extension\ExtensionManager;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

class ScopeFlagVisibility
{
    public function __construct(
        protected ExtensionManager $extensions
    ) {
    }

    public function __invoke(User $actor, Builder $query): void
    {
        $query
            ->whereHas('post', function (Builder $query) use ($actor): void {
                $query->whereVisibleTo($actor);
            })
            ->where(function (Builder $query) use ($actor): void {
                if ($this->extensions->isEnabled('flarum-tags')) {
                    $query
                        ->select('flags.*')
                        ->whereHas('post.discussion', fn (Builder $query) => $this->whereTagsGrantViewFlags($actor, $query));
                } elseif (! $actor->hasPermission('discussion.viewFlags')) {
                    $query->whereRaw('1 = 0');
                }
            });
    }

    /**
     * As in the tags DiscussionPolicy, every restricted tag must grant the
     * permission itself, and the global permission only decides when there are
     * none. `whereVisibleTo($actor, 'viewFlags')` can't be used: tags leaves
     * abilities starting with `view` unscoped.
     */
    protected function whereTagsGrantViewFlags(User $actor, Builder $query): void
    {
        if ($actor->isAdmin()) {
            return;
        }

        $grantingTagIds = $this->grantingTagIds($actor);

        $query->whereDoesntHave('tags', fn (Builder $query) => $query
            ->where('tags.is_restricted', true)
            ->whereNotIn('tags.id', $grantingTagIds));

        if (! $actor->hasPermission('discussion.viewFlags')) {
            $query->whereHas('tags', fn (Builder $query) => $query
                ->where('tags.is_restricted', true)
                ->whereIn('tags.id', $grantingTagIds));
        }
    }

    /**
     * @return int[]
     */
    protected function grantingTagIds(User $actor): array
    {
        $ids = [];

        foreach ($actor->getPermissions() as $permission) {
            if (preg_match('/^tag(\d+)\.discussion\.viewFlags$/', $permission, $matches)) {
                $ids[] = (int) $matches[1];
            }
        }

        return $ids;
    }
}
