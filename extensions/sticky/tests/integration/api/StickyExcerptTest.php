<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Sticky\tests\integration\api;

use Carbon\Carbon;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\EloquentBuffer;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class StickyExcerptTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-sticky');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Pinned', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'is_sticky' => true, 'last_post_number' => 1],
                ['id' => 2, 'title' => 'Plain one', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 2, 'comment_count' => 1, 'is_sticky' => false, 'last_post_number' => 1],
                ['id' => 3, 'title' => 'Plain two', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 3, 'comment_count' => 1, 'is_sticky' => false, 'last_post_number' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'number' => 1, 'content' => '<t><p>Welcome to the <STRONG><s>**</s>forum<e>**</e></STRONG> everyone</p></t>'],
                ['id' => 2, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'number' => 1, 'content' => '<t><p>An ordinary discussion</p></t>'],
                ['id' => 3, 'discussion_id' => 3, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'number' => 1, 'content' => '<t><p>Another ordinary discussion</p></t>'],
            ],
        ]);
    }

    /**
     * @return array{0: mixed, 1: string[]} decoded body and the SQL that touched the posts table
     */
    protected function listDiscussions(): array
    {
        $db = $this->database();
        $db->enableQueryLog();
        $db->flushQueryLog();

        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 2])
        );

        $this->assertEquals(200, $response->getStatusCode());

        // Only statements that select from posts; the discussion list's own
        // query may reference posts in a subquery.
        $table = preg_quote($db->getTablePrefix().'posts', '/');
        $postsQueries = array_values(array_filter(
            array_column($db->getQueryLog(), 'query'),
            fn (string $sql): bool => (bool) preg_match('/^select [^(]*? from '.$table.'\b/', str_replace(['`', '"'], '', $sql))
        ));
        $db->flushQueryLog();

        return [json_decode($response->getBody()->getContents(), true), $postsQueries];
    }

    #[Test]
    public function the_index_no_longer_serializes_first_posts(): void
    {
        [$body] = $this->listDiscussions();

        $includedPosts = array_filter($body['included'] ?? [], fn (array $r): bool => $r['type'] === 'posts');

        // Serializing an included post renders its full HTML through the
        // formatter and runs its visibility policies — for a plain-text
        // excerpt shown only on stickied rows. The excerpt is an attribute
        // now; no posts belong in the list payload.
        $this->assertCount(0, $includedPosts, 'The discussion list must not serialize posts.');
    }

    #[Test]
    public function sticky_discussions_carry_a_plain_text_excerpt(): void
    {
        [$body] = $this->listDiscussions();

        $byId = [];
        foreach ($body['data'] as $discussion) {
            $byId[$discussion['id']] = $discussion['attributes'];
        }

        // Formatting is stripped, not rendered: no tags, no markdown syntax.
        $this->assertSame('Welcome to the forum everyone', $byId['1']['firstPostExcerpt'] ?? null);

        // Non-sticky rows don't pay for or expose an excerpt.
        $this->assertArrayNotHasKey('firstPostExcerpt', $byId['2']);
        $this->assertArrayNotHasKey('firstPostExcerpt', $byId['3']);
    }

    protected function excerptFor(string $content): ?string
    {
        $this->database()->table('posts')->where('id', 1)->update(['content' => $content]);

        [$body] = $this->listDiscussions();

        $byId = [];
        foreach ($body['data'] as $discussion) {
            $byId[$discussion['id']] = $discussion['attributes'];
        }

        return $byId['1']['firstPostExcerpt'] ?? null;
    }

    #[Test]
    public function mentions_and_self_closing_bbcodes_read_like_the_rendered_post(): void
    {
        // Both tags hold their own source as text, which stripping alone
        // leaves behind.
        $this->assertSame(
            'Hi @admin, welcome',
            $this->excerptFor('<r><p>Hi <USERMENTION displayname="Karl" id="1">@"Karl"#1</USERMENTION>, welcome <UPL-IMAGE-PREVIEW url="https://example.com/a.png" uuid="abc">[upl-image-preview uuid=abc url=https://example.com/a.png]</UPL-IMAGE-PREVIEW></p></r>')
        );
    }

    #[Test]
    public function formatted_text_that_looks_like_a_bbcode_is_kept(): void
    {
        $this->assertSame(
            '[b] is for bold',
            $this->excerptFor('<r><p><B><s>**</s>[b] is for bold<e>**</e></B></p></r>')
        );
    }

    #[Test]
    public function post_and_group_mentions_read_as_their_name(): void
    {
        $this->assertSame(
            'Thanks admin and @Mods',
            $this->excerptFor('<r><p>Thanks <POSTMENTION discussionid="1" displayname="admin" id="1" number="1">@"admin"#p1</POSTMENTION> and <GROUPMENTION groupname="Mods" id="4">@"Mods"#g4</GROUPMENTION></p></r>')
        );
    }

    #[Test]
    public function tag_mentions_keep_their_source(): void
    {
        $this->assertSame(
            'See #support please',
            $this->excerptFor('<r><p>See<TAGMENTION id="1" slug="support" tagname="Support"> #support</TAGMENTION> please</p></r>')
        );
    }

    #[Test]
    public function mentions_without_a_saved_name_read_as_their_name(): void
    {
        $this->assertSame(
            'Hi @admin and admin',
            $this->excerptFor('<r><p>Hi <USERMENTION id="1" username="toby">@toby</USERMENTION> and <POSTMENTION discussionid="1" id="2" number="2" username="toby">@toby#2</POSTMENTION></p></r>')
        );
    }

    #[Test]
    #[TestWith(['Imported text, never parsed & saved as it was'])]
    #[TestWith(['<r><p>Cut off <B><s>**</s>half'])]
    #[TestWith([' '])]
    public function a_first_post_that_cannot_be_read_has_an_empty_excerpt(string $content): void
    {
        $this->assertSame('', $this->excerptFor($content));
    }

    #[Test]
    #[TestWith(['<s>These rules no longer apply</s>', 'These rules no longer apply'])]
    #[TestWith(['<USERMENTION id="1">@admin</USERMENTION>', '@admin'])]
    public function a_first_post_imported_without_the_usual_root_element_keeps_its_text(string $content, string $excerpt): void
    {
        $this->assertSame($excerpt, $this->excerptFor($content));
    }

    #[Test]
    public function a_first_post_that_cannot_be_read_leaves_other_excerpts_alone(): void
    {
        $this->database()->table('discussions')->where('id', 2)->update(['is_sticky' => true]);
        $this->database()->table('posts')->where('id', 2)->update(['content' => 'Imported <USERMENTION id="2"> & never parsed']);

        $this->assertSame(
            'Hi @admin',
            $this->excerptFor('<r><p>Hi <USERMENTION displayname="Karl" id="1">@"Karl"#1</USERMENTION></p></r>')
        );
    }

    #[Test]
    public function the_excerpt_costs_one_constrained_posts_query(): void
    {
        [, $postsQueries] = $this->listDiscussions();

        $this->assertCount(
            1,
            $postsQueries,
            "Expected exactly one batched posts query for sticky excerpts. Ran:\n".implode("\n", $postsQueries)
        );
    }

    #[Test]
    public function first_posts_loaded_before_serialization_are_not_left_in_the_buffer(): void
    {
        // An extension that eager loads firstPost leaves the excerpt nothing
        // to load. Only load() empties the buffer, so a sticky discussion
        // queued anyway would stay for the rest of the process.
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint->eagerLoad(['firstPost']))
        );

        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 2])
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertCount(0, EloquentBuffer::getBuffer(new Discussion(), 'firstPost') ?? []);
    }

    #[Test]
    public function explicitly_requesting_first_posts_still_serializes_them_for_every_row(): void
    {
        // Clients may include firstPost themselves (fof/synopsis does, for
        // excerpts on ALL discussions). The excerpt optimisation must not
        // interfere: pre-loading a constrained firstPost relation would make
        // the include serialize null for non-sticky rows.
        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 2])
                ->withQueryParams(['include' => 'firstPost'])
        );

        $this->assertEquals(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);

        $includedPosts = array_filter($body['included'] ?? [], fn (array $r): bool => $r['type'] === 'posts');
        $this->assertCount(3, $includedPosts, 'All three first posts must be included when explicitly requested.');

        foreach ($body['data'] as $discussion) {
            $this->assertSame(
                (string) $discussion['id'],
                $discussion['relationships']['firstPost']['data']['id'] ?? null,
                "Discussion {$discussion['id']} lost its firstPost linkage."
            );
        }
    }

    #[Test]
    public function a_sticky_discussion_included_in_a_posts_payload_serializes_safely(): void
    {
        // The posts index default-includes each post's discussion. When that
        // discussion is sticky, the excerpt field runs while the REQUEST's
        // primary resource is posts — the relationship lookup must target the
        // discussions resource explicitly, or the buffer is handed a null
        // relationship and crashes down its aggregate path.
        $response = $this->send(
            $this->request('GET', '/api/posts', ['authenticatedAs' => 2])
                ->withQueryParams(['filter' => ['discussion' => '1']])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);
        $discussions = array_values(array_filter($body['included'] ?? [], fn (array $r): bool => $r['type'] === 'discussions'));

        $this->assertNotEmpty($discussions);
        $this->assertSame('Welcome to the forum everyone', $discussions[0]['attributes']['firstPostExcerpt'] ?? null);
    }

    #[Test]
    public function disabling_the_excerpt_setting_removes_the_posts_query_entirely(): void
    {
        $this->setting('flarum-sticky.enable_display_excerpt', false);

        [$body, $postsQueries] = $this->listDiscussions();

        $this->assertCount(0, $postsQueries, "No posts query expected with excerpts disabled. Ran:\n".implode("\n", $postsQueries));

        foreach ($body['data'] as $discussion) {
            $this->assertArrayNotHasKey('firstPostExcerpt', $discussion['attributes']);
        }
    }
}
