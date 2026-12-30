<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\discussions;

use Carbon\Carbon;
use Flarum\Database\DatabaseRequirements;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\TestCase;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\Test;

class MariaDbError1020Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $dayAgo = Carbon::now()->subDay();

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'Primary 1', 'slug' => 'primary-1', 'is_primary' => true, 'position' => 0, 'parent_id' => null, 'discussion_count' => 1, 'last_posted_at' => $dayAgo, 'last_posted_discussion_id' => 1, 'last_posted_user_id' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Existing', 'user_id' => 1, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $dayAgo, 'last_posted_at' => $dayAgo, 'last_posted_user_id' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Text</p></t>'],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
            ],
        ]);
    }

    #[Test]
    public function a_new_discussion_succeeds_when_a_tag_row_changes_before_its_tags_are_linked(): void
    {
        $db = $this->database();

        if ($db->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('MariaDB error 1020 under snapshot isolation is specific to MariaDB.');
        }

        $version = DatabaseRequirements::normaliseVersion(
            (string) $db->selectOne('select version() as v')->v,
            true
        );

        if ($version === null || version_compare($version, '11.6.2', '<')) {
            $this->markTestSkipped('innodb_snapshot_isolation defaults apply from MariaDB 11.6.2.');
        }

        $other = $this->app()->getContainer()->make(ConnectionFactory::class)->make($db->getConfig(), 'concurrent-tag-update');
        $interleaved = false;

        $db->beforeExecuting(function (string $sql) use ($other, &$interleaved): void {
            if ($interleaved || ! preg_match('/^insert into [`"]?\w*discussion_tag[`"]?/i', $sql)) {
                return;
            }

            $interleaved = true;
            $other->table('tags')->where('id', 1)->update([
                'discussion_count' => 99,
            ]);
        });

        $pivotReads = 0;
        $db->listen(function (QueryExecuted $query) use (&$pivotReads): void {
            if (preg_match('/^select .* from [`"]?\w*discussion_tag[`"]? where/i', strtolower($query->sql))) {
                $pivotReads++;
            }
        });

        $response = $this->send(
            $this->request('POST', '/api/discussions', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'discussions',
                        'attributes' => ['title' => 'New', 'content' => 'First post'],
                        'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]],
                    ],
                ],
            ])
        );

        $other->disconnect();

        $body = (string) $response->getBody();
        $this->assertTrue($interleaved, 'The regression needs a concurrent tag update just before discussion_tag is written.');
        $this->assertEquals(201, $response->getStatusCode(), $body);
        $this->assertEquals(0, $pivotReads, 'New discussions should attach tags without reading existing pivot rows first.');

        $id = json_decode($body, true)['data']['id'];
        $this->assertNotNull(Discussion::find($id));
    }
}
