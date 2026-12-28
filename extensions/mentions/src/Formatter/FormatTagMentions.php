<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Formatter;

use Flarum\Http\SlugManager;
use Flarum\Locale\TranslatorInterface;
use Flarum\Tags\Tag;
use Illuminate\Database\Eloquent\Builder;
use Psr\Http\Message\ServerRequestInterface as Request;
use s9e\TextFormatter\Renderer;
use s9e\TextFormatter\Utils;

class FormatTagMentions
{
    use ChecksMentionVisibility;
    use LooksUpMentionedModels;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly SlugManager $slugManager
    ) {
    }

    public function __invoke(Renderer $renderer, mixed $context, string $xml, ?Request $request = null): string
    {
        $actor = $request?->getAttribute('actorReference')?->getActor();

        $xml = $this->moveTextBeforeOutOfMentions($xml);

        $tags = $this->mentionedModels($context, 'mentionsTags', $xml, 'TAGMENTION', Tag::query());

        return Utils::replaceAttributes($xml, 'TAGMENTION', function ($attributes) use ($tags, $actor) {
            // A mention's stored name is shown when its tag has been deleted,
            // so it has to be replaced when the tag is only hidden.
            if ($this->isHiddenFrom($actor, (int) $attributes['id'], $actor ? Tag::query() : $this->restrictedTags())) {
                $attributes['deleted'] = true;
                $attributes['tagname'] = $this->translator->trans('flarum-mentions.forum.tag_mention.unavailable_text');

                return $attributes;
            }

            /** @var Tag|null $tag */
            $tag = $tags->find($attributes['id']);

            if ($tag) {
                $attributes['deleted'] = false;
                $attributes['tagname'] = $tag->name;
                // Encoded, because a tag's slug can hold characters such as # and ?, and the template links to it as it is.
                $attributes['slug'] = rawurlencode($this->slugManager->forResource(Tag::class)->toSlug($tag));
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
     * Mentions parsed before 2.1.2 hold the character in front of the # (a
     * space, a line break, a bracket), which the template doesn't render.
     * A line break is restored as a <br> only after text or another <br>:
     * after other markup it may have been whitespace around a block.
     */
    protected function moveTextBeforeOutOfMentions(string $xml): string
    {
        if (! str_contains($xml, '<TAGMENTION')) {
            return $xml;
        }

        return preg_replace_callback(
            '/(<TAGMENTION\b[^>]*>)(&[^;]+;|[^&<])(?=#)/u',
            function (array $m) use ($xml) {
                [$tag, $offset] = $m[1];
                $character = $m[2][0];

                if ($character === "\n") {
                    $before = rtrim(substr($xml, max(0, $offset - 64), min(64, $offset)));

                    if (str_ends_with($before, '<br/>') || ! str_ends_with($before, '>')) {
                        $character = "<br/>\n";
                    }
                }

                return $character.$tag;
            },
            $xml,
            flags: PREG_OFFSET_CAPTURE
        );
    }

    /**
     * Renders without an actor may go to people who can see the forum when
     * guests cannot, and guests then cannot see its unrestricted tags either.
     */
    private function restrictedTags(): Builder
    {
        return Tag::query()->where(fn (Builder $query) => $query
            ->where('is_restricted', true)
            ->orWhereIn('parent_id', Tag::query()->where('is_restricted', true)->select('id')));
    }
}
