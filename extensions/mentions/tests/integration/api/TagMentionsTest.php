<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class TagMentionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-mentions');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'potato', 'email' => 'potato@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'toby', 'email' => 'toby@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 2, 'title' => __CLASS__, 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 3, 'first_post_id' => 4, 'comment_count' => 2],
            ],
            Post::class => [
                ['id' => 4, 'number' => 2, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 3, 'type' => 'comment', 'content' => '<r><TAGMENTION id="1" slug="test_old_slug" tagname="TestOldName">#test_old_slug</TAGMENTION></r>'],
                ['id' => 7, 'number' => 5, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 2021, 'type' => 'comment', 'content' => '<r><TAGMENTION id="999" slug="support" tagname="Support">#deleted_relation</TAGMENTION></r>'],
                ['id' => 8, 'number' => 6, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 4, 'type' => 'comment', 'content' => '<r><TAGMENTION id="2020" slug="i_am_a_deleted_tag" tagname="i_am_a_deleted_tag">#i_am_a_deleted_tag</TAGMENTION></r>'],
                ['id' => 10, 'number' => 11, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 4, 'type' => 'comment', 'content' => '<r><TAGMENTION id="5" slug="laravel">#laravel</TAGMENTION></r>'],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'Test', 'slug' => 'test', 'is_restricted' => 0],
                ['id' => 2, 'name' => 'Flarum', 'slug' => 'flarum', 'is_restricted' => 0],
                ['id' => 3, 'name' => 'Support', 'slug' => 'support', 'is_restricted' => 0],
                ['id' => 4, 'name' => 'Dev', 'slug' => 'dev', 'is_restricted' => 1],
                ['id' => 5, 'name' => 'Laravel "#t6 Tag', 'slug' => 'laravel', 'is_restricted' => 0],
                ['id' => 6, 'name' => 'Tatakai', 'slug' => '戦い', 'is_restricted' => 0],
                ['id' => 7, 'name' => 'WithIcon', 'slug' => 'withicon', 'is_restricted' => 0, 'icon' => 'fas fa-star', 'color' => '#ff0000'],
                ['id' => 8, 'name' => 'NoIcon', 'slug' => 'noicon', 'is_restricted' => 0, 'icon' => null, 'color' => null],
                ['id' => 9, 'name' => 'بی‌بی‌سی فارسی', 'slug' => "بی\u{200C}بی\u{200C}سی-فارسی", 'is_restricted' => 0],
                ['id' => 10, 'name' => 'हिन्दी', 'slug' => 'हिन्दी', 'is_restricted' => 0],
                ['id' => 11, 'name' => 'ශ්‍රී ලංකා', 'slug' => "ශ්\u{200D}රී-ලංකා", 'is_restricted' => 0],
                ['id' => 12, 'name' => 'বাংলা', 'slug' => 'বাংলা', 'is_restricted' => 0],
            ],
            'post_mentions_tag' => [
                ['post_id' => 4, 'mentions_tag_id' => 1],
                ['post_id' => 5, 'mentions_tag_id' => 2],
                ['post_id' => 6, 'mentions_tag_id' => 3],
                ['post_id' => 10, 'mentions_tag_id' => 4],
                ['post_id' => 10, 'mentions_tag_id' => 5],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'postWithoutThrottle'],
            ],
        ]);
    }

    #[Test]
    public function a_tag_mention_shows_the_tags_icon_image()
    {
        $this->database()->table('tags')->where('id', 1)->update(['icon' => 'fas fa-star', 'icon_image_path' => 'crest.webp', 'icon_image_scales' => 1]);

        $response = $this->send(
            $this->request('GET', '/api/posts/4')
        );

        $contents = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $contents);

        $html = json_decode($contents, true)['data']['attributes']['contentHtml'];

        // A single scale has no srcset.
        $this->assertMatchesRegularExpression('#<img class="icon IconImage" src="[^"]*/assets/icons/crest\.webp" alt="" style="height:auto;width:auto;max-height:1em;max-width:1.25em;vertical-align:-0.125em">#', $html);
        $this->assertStringNotContainsString('fa-star', $html);
    }

    #[Test]
    public function mentioning_a_valid_tag_with_valid_format_works()
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#flarum',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertStringNotContainsString('TagMention--deleted', $response['data']['attributes']['contentHtml']);
        $this->assertNotNull(CommentPost::find($response['data']['id'])->mentionsTags->find(2));
    }

    #[Test]
    public function mentioning_a_valid_tag_using_cjk_slug_with_valid_format_works()
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#戦い',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString('Tatakai', $response['data']['attributes']['contentHtml']);
        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertStringNotContainsString('TagMention--deleted', $response['data']['attributes']['contentHtml']);
        $this->assertNotNull(CommentPost::find($response['data']['id'])->mentionsTags->find(6));
    }

    /**
     * A joiner spells the word in Persian and Sinhala slugs, and \b doesn't count a spacing mark
     * (Mc) at the end of a Hindi or Bengali slug as part of it.
     */
    #[Test]
    #[DataProvider('slugsWithJoinersAndSpacingMarks')]
    public function mentioning_a_tag_whose_slug_has_a_joiner_or_ends_in_a_spacing_mark_works(string $content, int $tagId)
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => ['content' => $content],
                        'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => 2]]],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertSame([$tagId], CommentPost::find($response['data']['id'])->mentionsTags->modelKeys());
    }

    public static function slugsWithJoinersAndSpacingMarks(): array
    {
        return [
            'Persian, with ZWNJ' => ["See #بی\u{200C}بی\u{200C}سی-فارسی now", 9],
            'Hindi, ending in a spacing mark' => ['See #हिन्दी now', 10],
            'Sinhala, with ZWJ' => ["See #ශ්\u{200D}රී-ලංකා.", 11],
            'Bengali, ending in a spacing mark' => ['#বাংলা', 12],
            'Latin, followed by a hyphen' => ['About #test- and more', 1],
        ];
    }

    #[Test]
    public function mentioning_an_invalid_tag_doesnt_work()
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#franzofflarum',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertEquals('#franzofflarum', $response['data']['attributes']['content']);
        $this->assertStringNotContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertCount(0, CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function mentioning_a_tag_when_tags_disabled_does_not_cause_errors()
    {
        $this->extensions = ['flarum-mentions'];

        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#test',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertEquals('#test', $response['data']['attributes']['content']);
        $this->assertStringNotContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertNull(CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function mentioning_a_restricted_tag_doesnt_work_without_privileges()
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 3,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#dev',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertEquals('#dev', $response['data']['attributes']['content']);
        $this->assertStringNotContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertCount(0, CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function mentioning_a_restricted_tag_works_with_privileges()
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#dev',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertEquals('#dev', $response['data']['attributes']['content']);
        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertCount(1, CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function mentioning_multiple_tags_works()
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#test #flarum #support #laravel #franzofflarum',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString('Test', $response['data']['attributes']['contentHtml']);
        $this->assertStringContainsString('Flarum', $response['data']['attributes']['contentHtml']);
        $this->assertEquals('#test #flarum #support #laravel #franzofflarum', $response['data']['attributes']['content']);
        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertStringNotContainsString('TagMention--deleted', $response['data']['attributes']['contentHtml']);
        $this->assertCount(4, CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function tag_mentions_render_with_fresh_data()
    {
        $response = $this->send(
            $this->request('GET', '/api/posts/4', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString('Test', $response['data']['attributes']['contentHtml']);
        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertCount(1, CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function tag_mentions_dont_cause_errors_when_tags_disabled()
    {
        $this->extensions = ['flarum-mentions'];

        $response = $this->send(
            $this->request('GET', '/api/posts/4', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function tag_mentions_unparse_with_fresh_data()
    {
        $response = $this->send(
            $this->request('GET', '/api/posts/4', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString('#test', $response['data']['attributes']['content']);
        $this->assertCount(1, CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function deleted_tag_mentions_unparse_and_render_as_expected()
    {
        // No reason to hide a deleted tag's name.
        $deleted_text = 'i_am_a_deleted_tag';

        $response = $this->send(
            $this->request('GET', '/api/posts/8', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString($deleted_text, $response['data']['attributes']['contentHtml']);
        $this->assertStringContainsString("#$deleted_text", $response['data']['attributes']['content']);
        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertStringContainsString('TagMention--deleted', $response['data']['attributes']['contentHtml']);
        $this->assertCount(0, CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function deleted_tag_mentions_relation_unparse_and_render_as_expected()
    {
        // No reason to hide a deleted tag's name.
        $deleted_text = 'deleted_relation';

        $response = $this->send(
            $this->request('GET', '/api/posts/7', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString('Support', $response['data']['attributes']['contentHtml']);
        $this->assertStringContainsString("#$deleted_text", $response['data']['attributes']['content']);
        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertStringContainsString('TagMention--deleted', $response['data']['attributes']['contentHtml']);
        $this->assertCount(0, CommentPost::find($response['data']['id'])->mentionsTags);
    }

    #[Test]
    public function mentioning_a_tag_without_icon_renders_correctly()
    {
        // Regression test for https://github.com/flarum/framework/issues/4436
        // Tags without icons have icon=null; the renderer must not emit an icon
        // element and must not crash when color is also null.
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#noicon',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode($response->getBody(), true);
        $html = $body['data']['attributes']['contentHtml'];

        $this->assertStringContainsString('TagMention', $html);
        $this->assertStringNotContainsString('TagMention--deleted', $html);
        $this->assertStringContainsString('NoIcon', $html);
        // No icon element should be rendered
        $this->assertStringNotContainsString('<i class="icon', $html);
    }

    #[Test]
    public function mentioning_a_tag_with_icon_renders_the_icon()
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#withicon',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode($response->getBody(), true);
        $html = $body['data']['attributes']['contentHtml'];

        $this->assertStringContainsString('TagMention', $html);
        $this->assertStringContainsString('WithIcon', $html);
        $this->assertStringContainsString('fas fa-star', $html);
    }

    #[Test]
    public function editing_a_post_that_has_a_tag_mention_works()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/posts/10', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => [
                            'content' => '#laravel',
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $response = json_decode($response->getBody(), true);

        $this->assertStringContainsString('Laravel "#t6 Tag', $response['data']['attributes']['contentHtml']);
        $this->assertEquals('#laravel', $response['data']['attributes']['content']);
        $this->assertStringContainsString('TagMention', $response['data']['attributes']['contentHtml']);
        $this->assertNotNull(CommentPost::find($response['data']['id'])->mentionsTags->find(5));
    }

    #[Test]
    public function a_tag_mention_links_to_the_slug_the_tags_driver_gives_and_keeps_the_stored_one_as_its_text()
    {
        $this->setting('slug_driver_'.Tag::class, 'id_with_slug');

        $attributes = $this->replyWith('#flarum');

        $this->assertStringContainsString('href="http://localhost/t/2-flarum"', $attributes['contentHtml']);
        $this->assertEquals('#flarum', $attributes['content']);
    }

    #[Test]
    public function a_tag_mentions_link_encodes_the_slug()
    {
        // Slugs with these characters can't be typed as a mention, but a
        // mentioned tag can be given one later.
        $this->app();
        Tag::query()->whereKey(1)->update(['slug' => 'c#?100%']);

        $response = $this->send(
            $this->request('GET', '/api/posts/4', ['authenticatedAs' => 1])
        );

        $contents = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $contents);
        $this->assertStringContainsString(
            'href="http://localhost/t/c%23%3F100%25"',
            json_decode($contents, true)['data']['attributes']['contentHtml']
        );
    }

    /**
     * @param string $expected the post's HTML, with each mention shortened to [name]
     */
    #[Test]
    #[DataProvider('textAroundMentions')]
    public function a_tag_mention_keeps_the_text_around_it(string $content, string $expected)
    {
        $this->extension('flarum-markdown');

        $attributes = $this->replyWith($content);

        $this->assertSame($expected, $this->shortenMentions($attributes['contentHtml']));
        $this->assertSame($content, $attributes['content']);
    }

    public static function textAroundMentions(): array
    {
        return [
            'a space' => ['and #test', '<p>and [Test]</p>'],
            'a line break' => ["one\n#test", "<p>one<br>\n[Test]</p>"],
            'a new paragraph' => ["one\n\n#test", "<p>one</p>\n\n<p>[Test]</p>"],
            'brackets' => ['(#test)', '<p>([Test])</p>'],
            'an encoded character' => ['&#test', '<p>&amp;[Test]</p>'],
            'another mention' => ['#test #flarum', '<p>[Test] [Flarum]</p>'],
            'bold text' => ['**#test**', '<p><strong>[Test]</strong></p>'],
            'a list' => ['- #test', '<ul><li>[Test]</li></ul>'],
            'inline code' => ['`#test`', '<p><code>#test</code></p>'],
            'a link' => ['[x](#test)', '<p><a href="#test" rel="ugc nofollow">x</a></p>'],
            'a link around it' => ['[#test](http://example.org)', '<p><a href="http://example.org" rel="ugc nofollow">#test</a></p>'],
            'italic text' => ['*#test*', '<p><em>[Test]</em></p>'],
            'an escape' => ['\\#test', '<p>#test</p>'],
            'a word' => ['word#test', '<p>word#test</p>'],
            'a word in another script' => ['日本語#test', '<p>日本語#test</p>'],
            'another mention, of someone gone' => ['@“Gone”#test', '<p>@“Gone”#test</p>'],
            'a quote mark' => ['"#test"', '<p>"#test"</p>'],
            'a curly quote mark' => ['“#test”', '<p>“#test”</p>'],
        ];
    }

    /**
     * Posts saved up to 2.1.1 hold the character before the # inside the mention.
     */
    #[Test]
    #[DataProvider('textInsideMentions')]
    public function the_text_an_older_post_holds_inside_a_tag_mention_shows(string $xml, string $expected)
    {
        $this->extension('flarum-bbcode');

        $this->app();
        Post::query()->whereKey(4)->update(['content' => $xml]);

        $response = $this->send($this->request('GET', '/api/posts/4', ['authenticatedAs' => 1]));

        $contents = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $contents);
        $this->assertSame($expected, $this->shortenMentions(json_decode($contents, true)['data']['attributes']['contentHtml']));
    }

    public static function textInsideMentions(): array
    {
        $mention = fn (string $text): string => '<TAGMENTION id="1" slug="test" tagname="Test">'.$text.'</TAGMENTION>';

        return [
            'a space' => ['<r><p>and'.$mention(' #test').'</p></r>', '<p>and [Test]</p>'],
            'a line break' => ['<r><p>one'.$mention("\n#test").'</p></r>', "<p>one<br>\n[Test]</p>"],
            'a new paragraph' => ["<r><p>one</p>\n<p>".$mention("\n#test").'</p></r>', "<p>one</p>\n<p>\n[Test]</p>"],
            'the start of a quote' => ['<r><QUOTE><s>[quote]</s>'.$mention("\n#test").'<e>[/quote]</e></QUOTE></r>', "<blockquote class=\"uncited\"><div>\n[Test]</div></blockquote>"],
            'a bracket' => ['<r><p>'.$mention('(#test').')</p></r>', '<p>([Test])</p>'],
            'an encoded character' => ['<r><p>'.$mention('&amp;#test').'</p></r>', '<p>&amp;[Test]</p>'],
            'another mention' => ['<r><p>'.$mention('#test').$mention(' #test').'</p></r>', '<p>[Test] [Test]</p>'],
            'nothing, after a line break' => ["<r><p>one<br/>\n".$mention('#test').'</p></r>', "<p>one<br>\n[Test]</p>"],
            'nothing' => ['<r><p>and '.$mention('#test').'</p></r>', '<p>and [Test]</p>'],
        ];
    }

    private function shortenMentions(string $html): string
    {
        return preg_replace('~<a [^>]*class="TagMention.*?<span class="TagMention-text">(.*?)</span></a>~s', '[$1]', $html);
    }

    /**
     * @return array<string, mixed> The attributes of the new post.
     */
    private function replyWith(string $content): array
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => ['content' => $content],
                        'relationships' => [
                            'discussion' => ['data' => ['type' => 'discussions', 'id' => 2]],
                        ],
                    ],
                ],
            ])
        );

        $contents = (string) $response->getBody();

        $this->assertEquals(201, $response->getStatusCode(), $contents);

        return json_decode($contents, true)['data']['attributes'];
    }
}
