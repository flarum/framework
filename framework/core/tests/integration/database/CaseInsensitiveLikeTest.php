<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\database;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Flarum\User\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * @see https://github.com/flarum/framework/issues/5685
 */
class CaseInsensitiveLikeTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                // Core's validation allows ASCII usernames only; imports and extensions can write others.
                ['id' => 2, 'username' => 'Élodie', 'email' => 'elodie@machine.local', 'is_email_confirmed' => 1],
                ['id' => 3, 'username' => 'Ölaf_99', 'email' => 'olaf@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'Olaf-99', 'email' => 'olaf2@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'AÉlo', 'email' => 'aelo@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'f_99', 'email' => 'f99@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Über uns', 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1],
                ['id' => 2, 'title' => 'Something else', 'user_id' => 1, 'first_post_id' => 2, 'comment_count' => 1],
                ['id' => 3, 'title' => '100% sure', 'user_id' => 1, 'first_post_id' => 3, 'comment_count' => 1],
                ['id' => 4, 'title' => 'Größe', 'user_id' => 1, 'first_post_id' => 4, 'comment_count' => 1],
                ['id' => 5, 'title' => 'Über_alles', 'user_id' => 1, 'first_post_id' => 5, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Willkommen</p></t>'],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Ärger mit ΣΊΣΥΦΟΣ</p></t>'],
                ['id' => 3, 'discussion_id' => 3, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>1000 sure</p></t>'],
                ['id' => 4, 'discussion_id' => 4, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Maße</p></t>'],
                ['id' => 5, 'discussion_id' => 5, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>App\Models\User</p></t>'],
            ],
        ]);
    }

    public static function titlePatterns(): array
    {
        return [
            'lower case non-ASCII' => ['%über%', [1, 5]],
            'upper case non-ASCII' => ['%ÜBER UNS', [1]],
            'same case' => ['Über%', [1, 5]],
            'escaped underscore after non-ASCII' => ['%ÜBER\_%', [5]],
            'ASCII' => ['%SOMETHING%', [2]],
            'escaped percent is literal' => ['%100\%%', [3]],
            'underscore spans one non-ASCII letter' => ['GRÖ_E', [4]],
        ];
    }

    #[Test]
    #[DataProvider('titlePatterns')]
    public function where_like_ignores_case_of_every_letter(string $pattern, array $ids): void
    {
        $this->app();

        $this->assertEqualsCanonicalizing($ids, Discussion::query()->whereLike('title', $pattern)->pluck('id')->all());
    }

    #[Test]
    public function where_not_like_ignores_case_of_every_letter(): void
    {
        $this->app();

        $this->assertEqualsCanonicalizing([2, 3, 4], Discussion::query()->whereNotLike('title', '%ÜBER%')->pluck('id')->all());
    }

    #[Test]
    public function escaped_underscore_is_literal(): void
    {
        $this->app();

        $this->assertEqualsCanonicalizing([3, 6], User::query()->whereLike('username', '%f\_99')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([3, 4, 6], User::query()->whereLike('username', '%f_99')->pluck('id')->all());
    }

    #[Test]
    public function user_search_ignores_case_of_every_letter(): void
    {
        $this->assertSame(['2'], $this->ids('/api/users', 'élodie'));
        $this->assertSame(['2'], $this->ids('/api/users', 'ÉLODIE'));
    }

    #[Test]
    public function user_search_ranks_names_starting_with_the_text_first(): void
    {
        $this->assertSame(['2', '5'], $this->ids('/api/users', 'élo'));
    }

    #[Test]
    public function username_lookup_ignores_case_and_ranks_prefixes_first(): void
    {
        $this->assertSame([2, 5], $this->app()->getContainer()->make(UserRepository::class)->getIdsForUsername('élo'));
    }

    #[Test]
    public function username_lookup_treats_underscore_literally_and_ranks_exact_matches_first(): void
    {
        $this->assertSame([6, 3], $this->app()->getContainer()->make(UserRepository::class)->getIdsForUsername('f_99'));
    }

    #[Test]
    public function discussion_search_matches_titles_and_posts_in_any_case(): void
    {
        $this->setting('search_cjk_mode', '1');

        $this->assertSame(['1'], $this->ids('/api/discussions', 'über uns'));
        $this->assertSame(['2'], $this->ids('/api/discussions', 'ärger'));
        $this->assertSame(['2'], $this->ids('/api/discussions', 'σίσυφο'));
    }

    #[Test]
    public function post_search_matches_any_case(): void
    {
        $this->setting('search_cjk_mode', '1');

        $this->assertSame(['2'], $this->ids('/api/posts', 'ärger'));
    }

    #[Test]
    public function search_text_is_matched_literally(): void
    {
        $this->setting('search_cjk_mode', '1');

        $this->assertSame(['5'], $this->ids('/api/posts', 'app\models'));
        $this->assertSame([], $this->ids('/api/posts', '100%'));
        $this->assertSame([], $this->ids('/api/discussions', 'über alles'));
    }

    /**
     * @return string[]
     */
    private function ids(string $path, string $q): array
    {
        $response = $this->send(
            $this->request('GET', $path, ['authenticatedAs' => 1])->withQueryParams(['filter' => ['q' => $q]])
        );

        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return array_map(fn (array $row) => $row['id'], json_decode($body, true)['data']);
    }
}
