<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Formatter;

use Flarum\Locale\TranslatorInterface;
use Flarum\Tags\Tag;
use Flarum\User\Guest;
use Illuminate\Database\Eloquent\Builder;
use Psr\Http\Message\ServerRequestInterface as Request;
use s9e\TextFormatter\Renderer;
use s9e\TextFormatter\Utils;

class FormatTagMentions
{
    use ChecksMentionVisibility;
    use LooksUpMentionedModels;

    public function __construct(
        private readonly TranslatorInterface $translator
    ) {
    }

    public function __invoke(Renderer $renderer, mixed $context, string $xml, ?Request $request = null): string
    {
        $actor = $request?->getAttribute('actorReference')?->getActor();
        $viewer = $actor ?? new Guest();

        $tags = $this->mentionedModels($context, 'mentionsTags', $xml, 'TAGMENTION', Tag::query());

        return Utils::replaceAttributes($xml, 'TAGMENTION', function ($attributes) use ($tags, $actor, $viewer) {
            // A mention's stored name is shown when its tag has been deleted,
            // so it has to be replaced when the tag is only hidden.
            if ($this->isHiddenFrom($viewer, (int) $attributes['id'], $actor ? Tag::query() : $this->restrictedTags())) {
                $attributes['deleted'] = true;
                $attributes['tagname'] = $this->translator->trans('flarum-mentions.forum.tag_mention.unavailable_text');

                return $attributes;
            }

            /** @var Tag|null $tag */
            $tag = $tags->find($attributes['id']);

            if ($tag) {
                $attributes['deleted'] = false;
                $attributes['tagname'] = $tag->name;
                $attributes['slug'] = $tag->slug;
                $attributes['color'] = $tag->color ?? '';
                $attributes['icon'] = $tag->icon ?? '';
                $attributes['iconimage'] = $tag->icon_image_url ?? '';
                $attributes['iconsrcset'] = $tag->icon_image_srcset ?? '';
            } else {
                $attributes['deleted'] = true;
            }

            return $attributes;
        });
    }

    /**
     * Renders without an actor, such as emails, go to people who can see the
     * forum. Guests may not, and then cannot see its unrestricted tags either.
     */
    private function restrictedTags(): Builder
    {
        return Tag::query()->where(fn (Builder $query) => $query
            ->where('is_restricted', true)
            ->orWhereIn('parent_id', Tag::query()->where('is_restricted', true)->select('id')));
    }
}
