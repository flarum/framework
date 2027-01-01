<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Tests\integration\api;

use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\Test;

class NotificationListWithTagsQueryCountTest extends NotificationListQueryCountTest
{
    protected function setUp(): void
    {
        // Before mentions, which integrates with tags when tags is enabled.
        $this->extension('flarum-tags');

        parent::setUp();

        $numbers = range(1, self::NOTIFICATIONS);

        $this->prepareDatabase([
            Tag::class => array_map(fn (int $n): array => [
                'id' => $n, 'name' => "Tag $n", 'slug' => "tag-$n", 'position' => null, 'parent_id' => null,
            ], $numbers),
            'post_mentions_tag' => array_map(fn (int $n): array => ['post_id' => 100 + $n, 'mentions_tag_id' => $n], $numbers),
        ]);
    }

    // Messages lets a notification's subject include what it mentions, which
    // the API applies to posts too.
    #[Test]
    public function mentions_the_reader_cannot_see_are_not_included(): void
    {
        $this->extension('flarum-messages');
        $this->app();

        Group::query()->whereKey(12)->update(['is_hidden' => true]);
        Tag::query()->whereKey(3)->update(['is_restricted' => true]);

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
                ->withQueryParams(['include' => 'subject,subject.mentionsGroups,subject.mentionsTags'])
        );

        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $body);

        $included = collect(json_decode($body, true)['included']);

        $this->assertEqualsCanonicalizing(
            ['11', '13', '14', '15', '16', '17', '18'],
            $included->where('type', 'groups')->pluck('id')->all()
        );
        $this->assertEqualsCanonicalizing(
            ['1', '2', '4', '5', '6', '7', '8'],
            $included->where('type', 'tags')->pluck('id')->all()
        );
    }

    #[Test]
    public function authors_the_reader_cannot_see_are_not_included(): void
    {
        $this->extension('flarum-messages');
        $this->extend(
            (new Extend\ModelVisibility(User::class))
                ->scope(fn (User $actor, Builder $query) => $query->where('users.id', '!=', 28))
        );

        // The newest three, by users 26 to 28.
        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
                ->withQueryParams(['include' => 'subject.mentionsPosts.user', 'page' => ['limit' => 3]])
        );

        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $body);

        $this->assertEqualsCanonicalizing(
            ['26', '27'],
            collect(json_decode($body, true)['included'])->where('type', 'users')->pluck('id')->all()
        );
    }

    protected function mentions(int $n): string
    {
        return parent::mentions($n).' <TAGMENTION id="'.$n.'" slug="stale" tagname="Stale">#stale</TAGMENTION>';
    }

    protected function assertRendersMentions(int $n, string $html): void
    {
        parent::assertRendersMentions($n, $html);

        $this->assertStringContainsString("Tag $n", $html);
        $this->assertStringContainsString("/t/tag-$n", $html);
    }
}
