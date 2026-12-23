<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Formatter;

use Flarum\Group\Group;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;
use s9e\TextFormatter\Utils;

class UnparseGroupMentions
{
    use ReplacesMentionText;

    public function __construct(
        private readonly TranslatorInterface $translator
    ) {
    }

    public function __invoke(mixed $context, ?string $xml, ?User $viewer = null): ?string
    {
        if ($xml === null || ! $viewer || ! $ids = Utils::getAttributeValues($xml, 'GROUPMENTION', 'id')) {
            return $xml;
        }

        $visible = Group::query()->whereVisibleTo($viewer)->whereIn('id', array_unique($ids))->pluck('id')->flip();

        return $this->replaceMentionText(
            $xml,
            'GROUPMENTION',
            '@'.$this->translator->trans('flarum-mentions.forum.group_mention.deleted_text'),
            fn (int $id): bool => ! $visible->has($id)
        );
    }
}
