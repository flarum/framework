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
use Flarum\User\User;
use s9e\TextFormatter\Utils;

class UnparseTagMentions
{
    use ChecksMentionVisibility;
    use LooksUpMentionedModels;
    use ReplacesMentionText;

    public function __construct(
        private readonly TranslatorInterface $translator
    ) {
    }

    public function __invoke(mixed $context, ?string $xml, ?User $viewer = null): ?string
    {
        if ($xml === null) {
            return null;
        }

        if ($viewer) {
            $xml = $this->replaceMentionText(
                $xml,
                'TAGMENTION',
                $this->translator->trans('flarum-mentions.forum.tag_mention.unavailable_text'),
                fn (int $id): bool => $this->isHiddenFrom($viewer, $id, Tag::query())
            );
        }

        return $this->unparseTagMentionTags(
            $this->updateTagMentionTags($context, $xml)
        );
    }

    /**
     * Updates XML user mention tags before unparsing so that unparsing uses new tag names.
     */
    protected function updateTagMentionTags(mixed $context, string $xml): string
    {
        $tags = $this->mentionedModels($context, 'mentionsTags', $xml, 'TAGMENTION', Tag::query());

        return Utils::replaceAttributes($xml, 'TAGMENTION', function (array $attributes) use ($tags): array {
            /** @var Tag|null $tag */
            $tag = $tags->find($attributes['id']);

            if ($tag) {
                $attributes['tagname'] = $tag->name;
                $attributes['slug'] = $tag->slug;
            }

            return $attributes;
        });
    }

    /**
     * Transforms tag mention tags from XML to raw unparsed content with updated name.
     */
    protected function unparseTagMentionTags(string $xml): string
    {
        $tagName = 'TAGMENTION';

        if (! str_contains($xml, $tagName)) {
            return $xml;
        }

        return preg_replace(
            '/<'.preg_quote($tagName, '/').'\b[^>]*(?=\bid="([0-9]+)")[^>]*(?=\bslug="(.*)")[^>]*>@[^<]+<\/'.preg_quote($tagName, '/').'>/U',
            '#$2',
            $xml
        );
    }
}
