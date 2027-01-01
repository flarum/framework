<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions;

use Flarum\Extension\ExtensionManager;
use Flarum\Group\Group;
use Flarum\Http\UrlGenerator;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Collection;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Parser\Tag as FormatterTag;

/**
 * @TODO: refactor this lump of code into a mentionable models polymorphic system (for v2.0).
 */
class ConfigureMentions
{
    public const USER_MENTION_WITH_DISPLAY_NAME_REGEX = '/\B@["“](?<displayname>((?!"#[a-z]{0,3}[0-9]+).)+)["”]#(?<id>[0-9]+)\b/';
    public const USER_MENTION_WITH_USERNAME_REGEX = '/\B@(?<username>[a-z0-9_-]+)(?!#)/i';
    public const POST_MENTION_WITH_DISPLAY_NAME_REGEX = '/\B@["“](?<displayname>((?!"#[a-z]{0,3}[0-9]+).)+)["”]#p(?<id>[0-9]+)\b/';
    public const GROUP_MENTION_WITH_NAME_REGEX = '/\B@["“](?<groupname>((?!"#[a-z]{0,3}[0-9]+).)+)["|”]#g(?<id>[0-9]+)\b/';
    // Slugs can hold joiners (U+200C, U+200D), which spell words in Persian and Indic scripts, and
    // can end in a spacing mark, which \b doesn't count as part of a word (#हिन्दी). The slug ends
    // where no letter, number, mark, joiner or underscore follows, and not on a hyphen.
    public const TAG_MENTION_WITH_SLUG_REGEX = '/\B#(?<slug>[-_\p{L}\p{N}\p{M}\x{200C}\x{200D}]*[_\p{L}\p{N}\p{M}\x{200C}\x{200D}])(?![_\p{L}\p{N}\p{M}\x{200C}\x{200D}])/ui';

    /**
     * A group's or tag's icon: its uploaded image if it has one, otherwise its
     * Font Awesome icon. The attributes are filled in when the post renders.
     * Inline sizing also applies in notification emails, without forum CSS.
     */
    private const ICON_TEMPLATE = '
        <xsl:choose>
            <xsl:when test="string(@iconimage) != \'\'">
                <img class="icon IconImage" src="{@iconimage}" alt="" style="height:auto;width:auto;max-height:1em;max-width:1.25em;vertical-align:-0.125em">
                    <xsl:if test="string(@iconsrcset) != \'\'">
                        <xsl:attribute name="srcset"><xsl:value-of select="@iconsrcset"/></xsl:attribute>
                    </xsl:if>
                </img>
            </xsl:when>
            <xsl:when test="string(@icon) != \'\'">
                <i class="icon {@icon}"></i>
            </xsl:when>
        </xsl:choose>';

    public function __construct(
        protected UrlGenerator $url,
        protected ExtensionManager $extensions
    ) {
    }

    /**
     * Per-collection lookup indexes, so a mention is resolved by a keyed map
     * rather than by scanning the whole mentioned-models collection once per
     * mention (which is O(N^2) in the number of distinct models mentioned).
     *
     * Keyed on the collection object itself: the entry is dropped when the
     * collection is freed after a parse. A plain array keyed by object id
     * would be unsafe — PHP reuses an id once the object is gone, so a later
     * collection could read a previous one's stale index.
     *
     * @var \WeakMap<Collection, array<string, \Illuminate\Support\Collection>>
     */
    protected static \WeakMap $indexes;

    /**
     * A map from $key's value to the model, built once per collection.
     */
    protected static function indexBy(Collection $models, string $key): \Illuminate\Support\Collection
    {
        self::$indexes ??= new \WeakMap();
        self::$indexes[$models] ??= [];

        return self::$indexes[$models][$key] ??= $models->keyBy($key);
    }

    public function __invoke(Configurator $config): void
    {
        $this->configureUserMentions($config);
        $this->configurePostMentions($config);
        $this->configureGroupMentions($config);

        if ($this->extensions->isEnabled('flarum-tags')) {
            $this->configureTagMentions($config);
        }
    }

    private function configureUserMentions(Configurator $config): void
    {
        $config->rendering->parameters['PROFILE_URL'] = $this->url->to('forum')->route('user', ['username' => '']);

        $tagName = 'USERMENTION';

        $tag = $config->tags->add($tagName);
        $tag->attributes->add('displayname');
        $tag->attributes->add('id')->filterChain->append('#uint');

        $tag->template = '
            <xsl:choose>
                <xsl:when test="@deleted != 1">
                    <a href="{$PROFILE_URL}{@slug}" class="UserMention" data-id="{@id}">@<xsl:value-of select="@displayname"/></a>
                </xsl:when>
                <xsl:otherwise>
                    <span class="UserMention UserMention--deleted">@<xsl:value-of select="@displayname"/></span>
                </xsl:otherwise>
            </xsl:choose>';

        $tag->filterChain->prepend([static::class, 'addUserId'])
            ->setJS('function(tag) { return flarum.extensions["flarum-mentions"].filterUserMentions(tag); }')
            ->addParameterByName('mentions');

        $tag->filterChain->append([static::class, 'dummyFilter'])
            ->setJs('function(tag) { return flarum.extensions["flarum-mentions"].postFilterUserMentions(tag); }');

        $config->Preg->match(self::USER_MENTION_WITH_DISPLAY_NAME_REGEX, $tagName);
        $config->Preg->match(self::USER_MENTION_WITH_USERNAME_REGEX, $tagName);
    }

    /**
     * @param array{users: Collection<int, User>}|null $mentions
     */
    public static function addUserId(FormatterTag $tag, ?array $mentions): ?bool
    {
        $allow_username_format = (bool) resolve(SettingsRepositoryInterface::class)->get('flarum-mentions.allow_username_format');

        // When mentions is null, load the user on-demand
        if ($mentions === null) {
            if ($tag->hasAttribute('username') && $allow_username_format) {
                $user = User::query()->where('username', $tag->getAttribute('username'))->first();
            } elseif ($tag->hasAttribute('id')) {
                $user = User::query()->where('id', $tag->getAttribute('id'))->first();
            }
        } else {
            if ($tag->hasAttribute('username') && $allow_username_format) {
                $user = self::indexBy($mentions['users'], 'username')->get($tag->getAttribute('username'));
            } elseif ($tag->hasAttribute('id')) {
                $user = self::indexBy($mentions['users'], 'id')->get($tag->getAttribute('id'));
            }
        }

        if (isset($user)) {
            $tag->setAttribute('id', (string) $user->id);
            $tag->setAttribute('displayname', $user->display_name);

            return true;
        }

        $tag->invalidate();

        return null;
    }

    private function configurePostMentions(Configurator $config): void
    {
        $config->rendering->parameters['DISCUSSION_URL'] = $this->url->to('forum')->route('discussion', ['id' => '']);

        $tagName = 'POSTMENTION';

        $tag = $config->tags->add($tagName);

        $tag->attributes->add('displayname');
        $tag->attributes->add('number')->filterChain->append('#uint');
        $tag->attributes->add('discussionid')->filterChain->append('#uint');
        $tag->attributes->add('id')->filterChain->append('#uint');

        $tag->template = '
            <xsl:choose>
                <xsl:when test="@deleted != 1">
                    <a href="{$DISCUSSION_URL}{@discussionid}/{@number}" class="PostMention" data-id="{@id}"><i class="icon fas fa-reply"></i><xsl:value-of select="@displayname"/></a>
                </xsl:when>
                <xsl:otherwise>
                    <span class="PostMention PostMention--deleted" data-id="{@id}"><i class="icon fas fa-reply"></i><xsl:value-of select="@displayname"/></span>
                </xsl:otherwise>
            </xsl:choose>';

        $tag->filterChain
            ->prepend([static::class, 'addPostId'])
            ->setJS('function(tag) { return flarum.extensions["flarum-mentions"].filterPostMentions(tag); }')
            ->addParameterByName('mentions');

        $tag->filterChain->append([static::class, 'dummyFilter'])
            ->setJs('function(tag) { return flarum.extensions["flarum-mentions"].postFilterPostMentions(tag); }');

        $config->Preg->match(self::POST_MENTION_WITH_DISPLAY_NAME_REGEX, $tagName);
    }

    /**
     * @param array{posts: Collection<int, Post>}|null $mentions
     */
    public static function addPostId(FormatterTag $tag, ?array $mentions): ?bool
    {
        // When mentions is null, load the post on-demand
        if ($mentions === null) {
            $post = Post::query()->with('user')->find($tag->getAttribute('id'));
        } else {
            $post = self::indexBy($mentions['posts'], 'id')->get($tag->getAttribute('id'));
        }

        if ($post) {
            $tag->setAttribute('discussionid', (string) $post->discussion_id);
            $tag->setAttribute('number', (string) $post->number);

            if ($post->user) {
                $tag->setAttribute('displayname', $post->user->display_name);
            }

            return true;
        }

        return null;
    }

    private function configureGroupMentions(Configurator $config): void
    {
        $tagName = 'GROUPMENTION';

        $tag = $config->tags->add($tagName);
        $tag->attributes->add('groupname');
        $tag->attributes->add('id')->filterChain->append('#uint');

        $tag->template = '
            <xsl:choose>
                <xsl:when test="@deleted != 1">
                    <xsl:choose>
                        <xsl:when test="string(@color) != \'\'">
                            <span class="GroupMention GroupMention--colored" style="--color:{@color};">
                                <span class="GroupMention-name">@<xsl:value-of select="@groupname"/></span>
                                '.self::ICON_TEMPLATE.'
                            </span>
                        </xsl:when>
                        <xsl:otherwise>
                            <span class="GroupMention">
                                <span class="GroupMention-name">@<xsl:value-of select="@groupname"/></span>
                                '.self::ICON_TEMPLATE.'
                            </span>
                        </xsl:otherwise>
                    </xsl:choose>
                </xsl:when>
                <xsl:otherwise>
                    <span class="GroupMention GroupMention--deleted">
                        <span class="GroupMention-name">@<xsl:value-of select="@groupname"/></span>
                        '.self::ICON_TEMPLATE.'
                    </span>
                </xsl:otherwise>
            </xsl:choose>';

        $tag->filterChain->prepend([static::class, 'addGroupId'])
            ->setJS('function(tag) { return flarum.extensions["flarum-mentions"].filterGroupMentions(tag); }')
            ->addParameterByName('actor')
            ->addParameterByName('mentions');

        $tag->filterChain->append([static::class, 'dummyFilter'])
            ->setJS('function(tag) { return flarum.extensions["flarum-mentions"].postFilterGroupMentions(tag); }');

        $config->Preg->match(self::GROUP_MENTION_WITH_NAME_REGEX, $tagName);
    }

    /**
     * @param array{groups: Collection<int, Group>}|null $mentions
     */
    public static function addGroupId(FormatterTag $tag, ?User $actor, ?array $mentions): ?bool
    {
        $id = $tag->getAttribute('id');

        // When actor is null, skip permission check (e.g., in email context)
        if ($actor !== null && ($actor->cannot('mentionGroups') || in_array($id, [Group::GUEST_ID, Group::MEMBER_ID]))) {
            $tag->invalidate();

            return false;
        }

        // When mentions is null, load the group on-demand
        if ($mentions === null) {
            $group = Group::query()->find($id);
        } else {
            $group = self::indexBy($mentions['groups'], 'id')->get($id);
        }

        if ($group) {
            $tag->setAttribute('id', (string) $group->id);
            $tag->setAttribute('groupname', $group->name_plural);

            return true;
        }

        $tag->invalidate();

        return null;
    }

    private function configureTagMentions(Configurator $config): void
    {
        $config->rendering->parameters['TAG_URL'] = $this->url->to('forum')->route('tag', ['slug' => '']);

        $tagName = 'TAGMENTION';

        $tag = $config->tags->add($tagName);
        $tag->attributes->add('tagname');
        $tag->attributes->add('slug');
        $tag->attributes->add('id')->filterChain->append('#uint');

        $tag->template = '
            <xsl:choose>
                <xsl:when test="@deleted != 1">
                    <a href="{$TAG_URL}{@slug}" data-id="{@id}">
                        <xsl:attribute name="class">
                            <xsl:choose>
                                <xsl:when test="@color != \'\'">
                                    <xsl:text>TagMention TagMention--colored</xsl:text>
                                </xsl:when>
                                <xsl:otherwise>
                                    <xsl:text>TagMention</xsl:text>
                                </xsl:otherwise>
                            </xsl:choose>
                        </xsl:attribute>
                        <xsl:attribute name="style">
                            <xsl:choose>
                                <xsl:when test="@color != \'\'">
                                    <xsl:text>--color:</xsl:text>
                                    <xsl:value-of select="@color"/>
                                </xsl:when>
                            </xsl:choose>
                        </xsl:attribute>
                        <span class="TagMention-text">
                            '.self::ICON_TEMPLATE.'
                            <xsl:value-of select="@tagname"/>
                        </span>
                    </a>
                </xsl:when>
                <xsl:otherwise>
                    <span class="TagMention TagMention--deleted" data-id="{@id}">
                        <span class="TagMention-text">
                            <xsl:value-of select="@tagname"/>
                        </span>
                    </span>
                </xsl:otherwise>
            </xsl:choose>';

        $tag->filterChain
            ->prepend([static::class, 'addTagId'])
            ->setJS('function(tag) { return flarum.extensions["flarum-mentions"].filterTagMentions(tag); }')
            ->addParameterByName('mentions');

        // A lookbehind in the regex would do, but TextFormatter can't convert one to JavaScript.
        $tag->filterChain
            ->prepend([static::class, 'rejectTagMentionAfterQuote'])
            ->setJS('function(tag, text) { return flarum.extensions["flarum-mentions"].rejectTagMentionAfterQuote(tag, text); }')
            ->addParameterByName('text');

        // PHP's \B already knows about letters outside ASCII.
        $tag->filterChain
            ->prepend([static::class, 'dummyFilter'])
            ->setJS('function(tag, text) { return flarum.extensions["flarum-mentions"].rejectTagMentionInWord(tag, text); }')
            ->addParameterByName('text');

        $tag->filterChain
            ->append([static::class, 'dummyFilter'])
            ->setJS('function(tag) { return flarum.extensions["flarum-mentions"].postFilterTagMentions(tag); }');

        // TextFormatter doesn't convert \p{M} to JavaScript, where \w only matches ASCII.
        $regex = str_replace('_\p{L}\p{N}\p{M}', '\w\pM'.$this->wordCharacterRanges(), self::TAG_MENTION_WITH_SLUG_REGEX);

        $config->Preg->match($regex, $tagName);
    }

    /**
     * The letters, numbers and marks outside ASCII, up to U+FFFF, as ranges for a character class.
     */
    private function wordCharacterRanges(): string
    {
        $characters = implode('', array_map(mb_chr(...), [...range(0x80, 0xD7FF), ...range(0xE000, 0xFFFF)]));

        preg_match_all('/[\p{L}\p{N}\p{M}]+/u', $characters, $matches);

        return implode('', array_map(
            fn (string $range): string => sprintf('\x{%04X}-\x{%04X}', mb_ord($range), mb_ord(mb_substr($range, -1))),
            $matches[0]
        ));
    }

    /**
     * @param array{tags: Collection<int, Tag>}|null $mentions
     */
    public static function addTagId(FormatterTag $tag, ?array $mentions): ?bool
    {
        // When mentions is null, load the tag on-demand
        if ($mentions === null) {
            $slug = $tag->getAttribute('slug');
            $model = Tag::query()->where('slug', $slug)->first();
        } else {
            /** @var Tag|null $model */
            $model = self::indexBy($mentions['tags'], 'slug')->get($tag->getAttribute('slug'));
        }

        if ($model) {
            $tag->setAttribute('id', (string) $model->id);
            $tag->setAttribute('tagname', $model->name);

            return true;
        }

        return null;
    }

    public static function rejectTagMentionAfterQuote(FormatterTag $tag, string $text): void
    {
        if (static::isAfterQuote($text, $tag->getPos(), $tag->getAttribute('slug'))) {
            $tag->invalidate();
        }
    }

    /**
     * Whether the # at $pos may end a mention by display name (@"Name"#p1, #1
     * or #g1) that didn't resolve. Swedish and Finnish open quotes with ”, so
     * after it only a slug shaped like one of those endings counts.
     */
    public static function isAfterQuote(string $text, int $pos, string $slug): bool
    {
        $before = substr($text, max(0, $pos - 3), min(3, $pos));

        if (str_ends_with($before, '"') || str_ends_with($before, '“')) {
            return true;
        }

        return str_ends_with($before, '”') && preg_match('/^[a-z]{0,3}[0-9]+$/i', $slug) === 1;
    }

    /**
     * Used when only an append JS filter is needed,
     * to add post tag validation attributes.
     */
    public static function dummyFilter(): bool
    {
        return true;
    }
}
