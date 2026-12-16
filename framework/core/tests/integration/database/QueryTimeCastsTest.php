<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\database;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Flarum\Discussion\Discussion;
use Flarum\Http\AccessToken;
use Flarum\Http\SessionAccessToken;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class QueryTimeCastsTest extends TestCase
{
    public static function models(): array
    {
        return [
            [Discussion::class, Discussion::class],
            [Post::class, CommentPost::class],
            [AccessToken::class, SessionAccessToken::class],
        ];
    }

    #[Test]
    #[DataProvider('models')]
    public function query_time_casts_only_apply_to_the_hydrated_result(string $model, string $expectedClass): void
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion', 'user_id' => 1],
            ],
            Post::class => [
                ['discussion_id' => 1, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t>Post</t>'],
            ],
            AccessToken::class => [
                ['token' => 'a', 'user_id' => 1, 'type' => 'session', 'last_activity_at' => '2026-01-01 00:00:00'],
            ],
        ]);
        $this->app();

        $query = fn () => $model::query()->select('*')->selectRaw("'2026-01-01 00:00:00' as query_time");

        $this->assertSame('2026-01-01 00:00:00', $query()->firstOrFail()->query_time);

        $result = $query()->withCasts(['query_time' => 'datetime'])->firstOrFail();

        $this->assertInstanceOf($expectedClass, $result);
        $this->assertInstanceOf(CarbonInterface::class, $result->query_time);
        $this->assertSame('2026-01-01 00:00:00', $query()->firstOrFail()->query_time);
    }

    public static function customTypes(): array
    {
        return [
            [Post::class, ImmutablePost::class],
            [AccessToken::class, ImmutableAccessToken::class],
        ];
    }

    #[Test]
    #[DataProvider('customTypes')]
    public function query_casts_preserve_casts_declared_by_the_type(string $model, string $type): void
    {
        $this->app();
        $model::setModel('immutable', $type);

        $result = (new $model)->mergeCasts(['query_time' => 'datetime'])->newFromBuilder([
            'type' => 'immutable',
            'created_at' => '2026-01-01 00:00:00',
            'query_time' => '2026-01-02 00:00:00',
        ]);

        $this->assertInstanceOf(CarbonImmutable::class, $result->created_at);
        $this->assertInstanceOf(CarbonInterface::class, $result->query_time);
    }
}

class ImmutablePost extends Post
{
    protected $casts = ['created_at' => 'immutable_datetime'];
}

class ImmutableAccessToken extends AccessToken
{
    protected $casts = ['created_at' => 'immutable_datetime'];
}
