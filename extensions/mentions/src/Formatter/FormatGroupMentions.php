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
use Flarum\User\Guest;
use Psr\Http\Message\ServerRequestInterface;
use s9e\TextFormatter\Renderer;
use s9e\TextFormatter\Utils;

class FormatGroupMentions
{
    use ChecksMentionVisibility;
    use LooksUpMentionedModels;

    public function __construct(
        private readonly TranslatorInterface $translator
    ) {
    }

    public function __invoke(Renderer $renderer, mixed $context, string $xml, ?ServerRequestInterface $request = null): string
    {
        $actor = $request?->getAttribute('actorReference')?->getActor() ?? new Guest();

        $groups = $this->mentionedModels($context, 'mentionsGroups', $xml, 'GROUPMENTION', Group::query());

        return Utils::replaceAttributes($xml, 'GROUPMENTION', function ($attributes) use ($groups, $actor) {
            /** @var Group|null $group */
            $group = $groups->find($attributes['id']);

            if ($group && ! $this->isHiddenFrom($actor, $group->id, Group::query())) {
                $attributes['groupname'] = $group->name_plural;
                $attributes['icon'] = $group->icon ?? 'fas fa-at';
                $attributes['iconimage'] = $group->icon_image_url ?? '';
                $attributes['iconsrcset'] = $group->icon_image_srcset ?? '';
                $attributes['color'] = $group->color;
                $attributes['deleted'] = false;
            } else {
                $attributes['groupname'] = $this->translator->trans('flarum-mentions.forum.group_mention.deleted_text');
                $attributes['icon'] = '';
                $attributes['iconimage'] = '';
                $attributes['iconsrcset'] = '';
                $attributes['deleted'] = true;
            }

            return $attributes;
        });
    }
}
