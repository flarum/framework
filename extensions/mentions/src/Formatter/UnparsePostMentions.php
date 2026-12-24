<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Formatter;

use Flarum\Locale\TranslatorInterface;
use Flarum\Post\Post;
use Flarum\User\User;
use s9e\TextFormatter\Utils;

class UnparsePostMentions
{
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

        if ($viewer && $ids = Utils::getAttributeValues($xml, 'POSTMENTION', 'id')) {
            $visible = Post::query()->whereVisibleTo($viewer)->whereIn('id', array_unique($ids))->pluck('id')->flip();

            $xml = $this->replaceMentionText(
                $xml,
                'POSTMENTION',
                $this->translator->trans('flarum-mentions.forum.post_mention.deleted_text'),
                fn (int $id): bool => ! $visible->has($id)
            );
        }

        return $this->unparsePostMentionTags(
            $this->updatePostMentionTags($context, $xml)
        );
    }

    /**
     * Updates XML post mention tags before unparsing so that unparsing uses new display names.
     */
    protected function updatePostMentionTags(mixed $context, string $xml): string
    {
        $posts = $this->mentionedModels($context, 'mentionsPosts', $xml, 'POSTMENTION', Post::query()->with('user'));

        return Utils::replaceAttributes($xml, 'POSTMENTION', function ($attributes) use ($posts) {
            /** @var Post|null $post */
            $post = $posts->find($attributes['id']);

            if ($post && $post->user) {
                $attributes['displayname'] = $post->user->display_name;
            }

            if (! $post) {
                $attributes['displayname'] = $this->translator->trans('flarum-mentions.forum.post_mention.deleted_text');
            }

            if ($post && ! $post->user) {
                $attributes['displayname'] = $this->translator->trans('core.lib.username.deleted_text');
            }

            $attributes['displayname'] = preg_replace('/[\r\n\x{2028}\x{2029}]+/u', ' ', $attributes['displayname']);

            if (str_contains($attributes['displayname'], '"#')) {
                $attributes['displayname'] = preg_replace('/"#[a-z]{0,3}[0-9]+/', '_', $attributes['displayname']);
            }

            return $attributes;
        });
    }

    /**
     * Transforms post mention tags from XML to raw unparsed content with updated format and display name.
     */
    protected function unparsePostMentionTags(string $xml): string
    {
        $tagName = 'POSTMENTION';

        if (! str_contains($xml, $tagName)) {
            return $xml;
        }

        return preg_replace(
            '/<'.preg_quote($tagName, '/').'\b[^>]*(?=\bdisplayname="(.*)")[^>]*(?=\bid="([0-9]+)")[^>]*>@[^<]+<\/'.preg_quote($tagName, '/').'>/U',
            '@"$1"#p$2',
            $xml
        );
    }
}
