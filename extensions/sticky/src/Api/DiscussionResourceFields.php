<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Sticky\Api;

use DOMDocument;
use DOMXPath;
use Flarum\Api\Context;
use Flarum\Api\Resource\EloquentBuffer;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Locale\TranslatorInterface;
use Flarum\Post\CommentPost;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Sticky\Event\DiscussionWasStickied;
use Flarum\Sticky\Event\DiscussionWasUnstickied;
use Flarum\User\User;
use WeakMap;

class DiscussionResourceFields
{
    /**
     * The excerpts still to be resolved for each actor.
     *
     * @var WeakMap<User, ExcerptMentions>
     */
    private readonly WeakMap $pendingMentions;

    public function __construct(
        protected readonly ExtensionManager $extensions,
        protected readonly TranslatorInterface $translator
    ) {
        $this->pendingMentions = new WeakMap();
    }

    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('isSticky')
                ->description('Whether the discussion is pinned to the top of discussion lists.')
                ->writable(function (Discussion $discussion, Context $context): bool {
                    return $context->updating()
                        && $context->getActor()->can('sticky', $discussion);
                })
                ->set(function (Discussion $discussion, bool $isSticky, Context $context): void {
                    $actor = $context->getActor();

                    if ($discussion->is_sticky === $isSticky) {
                        return;
                    }

                    $discussion->is_sticky = $isSticky;

                    $discussion->raise(
                        $discussion->is_sticky
                            ? new DiscussionWasStickied($discussion, $actor)
                            : new DiscussionWasUnstickied($discussion, $actor)
                    );
                }),
            Schema\Boolean::make('canSticky')
                ->get(fn (Discussion $discussion, Context $context): bool => $context->getActor()->can('sticky', $discussion)),
            Schema\Str::make('firstPostExcerpt')
                ->description('Plain-text start of the first post. Only on sticky discussions, when the forum shows excerpts.')
                ->nullable()
                ->visible(function (Discussion $discussion): bool {
                    return $discussion->is_sticky
                        && (bool) resolve(SettingsRepositoryInterface::class)->get('flarum-sticky.enable_display_excerpt');
                })
                ->get(function (Discussion $discussion, Context $context): \Closure {
                    // Batch the sticky rows' first posts through the
                    // relationship buffer: one query per page, non-sticky
                    // rows untouched. Pre-loading the relation at the
                    // endpoint instead would mark it loaded (null) on every
                    // row and break clients that explicitly include
                    // firstPost for all discussions, like fof/synopsis.
                    if (! $discussion->relationLoaded('firstPost')) {
                        EloquentBuffer::add($discussion, 'firstPost');
                    }

                    $actor = $context->getActor();
                    $mentions = $this->pendingMentions[$actor] ??= new ExcerptMentions($actor);
                    $mentions->add($discussion);

                    return function () use ($discussion, $context, $actor, $mentions): ?string {
                        // Rows added later start a new batch, so names don't
                        // stay cached for as long as the actor object lives.
                        if (($this->pendingMentions[$actor] ?? null) === $mentions) {
                            unset($this->pendingMentions[$actor]);
                        }

                        if (! $discussion->relationLoaded('firstPost')) {
                            // Look the relationship up on the discussions
                            // resource itself — $context->collection is the
                            // REQUEST's primary resource, which is a different
                            // one whenever a sticky discussion is serialized
                            // as an included resource (e.g. of a posts
                            // request), and a null relationship sends the
                            // buffer down its aggregate path.
                            $resource = $context->api->getResource('discussions');

                            /** @var Schema\Relationship\ToOne|null $relationship */
                            $relationship = collect($context->fields($resource))->first(fn ($field): bool => $field->name === 'firstPost');

                            EloquentBuffer::load($discussion, 'firstPost', $relationship, $context);
                        }

                        $post = $discussion->getRelation('firstPost');

                        if (! $post instanceof CommentPost || empty($post->parsed_content)) {
                            return null;
                        }

                        // Plain text straight from the stored XML: no
                        // formatter render and no per-post policies — the
                        // things that made including the whole post expensive.
                        // That also skips what updates and hides mentions, so
                        // it is done here.
                        $plain = trim(preg_replace('/\s+/', ' ', $this->plainText($post->parsed_content, $mentions)) ?? '');

                        // The frontend truncates to its own display length;
                        // cap here only to keep pathological first posts off
                        // the wire.
                        return mb_substr($plain, 0, 200);
                    };
                }),
        ];
    }

    /**
     * s9e keeps the source of mentions and self-closing BBCodes as their text,
     * not as the <s> and <e> markers that hold the rest of the formatting.
     */
    protected function plainText(string $xml, ExcerptMentions $mentions): string
    {
        $dom = new DOMDocument();

        // Imported or damaged posts aren't always valid. One must not fail the whole discussion list.
        if (! $dom->loadXML($xml, LIBXML_COMPACT | LIBXML_PARSEHUGE | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return '';
        }

        $xpath = new DOMXPath($dom);

        foreach (iterator_to_array($xpath->query('/*//*[not(*)]')) as $node) {
            $name = $node->nodeName;
            $id = (int) $node->getAttribute('id');

            $text = match ($name) {
                'USERMENTION' => '@'.$this->displayName($mentions->user($id)),
                'POSTMENTION' => ($post = $mentions->post($id))
                    ? $this->displayName($post->user)
                    : $this->unavailableText('post_mention'),
                'GROUPMENTION' => ($group = $mentions->group($id))
                    ? '@'.$group->name_plural
                    : $this->unavailableText('group_mention', '@'),
                default => $name === strtoupper($name) && str_starts_with(strtolower($node->textContent), '['.strtolower($name)) ? '' : null,
            };

            if ($text !== null) {
                $node->parentNode->replaceChild($dom->createTextNode($text), $node);
            }
        }

        // Last: without its markers, formatted text can look like a BBCode's source.
        foreach (iterator_to_array($xpath->query('/*//s | /*//e')) as $node) {
            $node->parentNode->removeChild($node);
        }

        return $dom->documentElement->textContent;
    }

    protected function displayName(?User $user): string
    {
        return $user->display_name ?? $this->translator->trans('core.lib.username.deleted_text');
    }

    /**
     * Without flarum/mentions there is no such text, and the rendered post
     * shows the mention's source as well.
     */
    protected function unavailableText(string $type, string $prefix = ''): ?string
    {
        return $this->extensions->isEnabled('flarum-mentions')
            ? $prefix.$this->translator->trans("flarum-mentions.forum.$type.deleted_text")
            : null;
    }
}
