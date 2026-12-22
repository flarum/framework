<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Filter;

use Flarum\Mentions\UserMentionCount;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Search\ValidateFilterTrait;

/**
 * @implements FilterInterface<DatabaseSearchState>
 */
class ProfileMentionFilter implements FilterInterface
{
    use ValidateFilterTrait;

    public function getFilterKey(): string
    {
        return 'profileMention';
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        // Moderators can see hidden and pending posts, but neither contributes
        // to the profile badge. Keep general mention searches unrestricted.
        $query = UserMentionCount::countedPosts($state->getQuery()->getQuery());
        $mentions = $query->newQuery()
            ->from('post_mentions_user')
            ->select('post_id')
            ->where('mentions_user_id', $this->asInt($value));

        $query->whereIn('posts.id', $mentions, 'and', $negate);
    }
}
