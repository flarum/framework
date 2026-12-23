<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\discussions;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SearchPhrasesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database()->rollBack();

        // FULLTEXT indexing does not happen inside a transaction, so this data is
        // inserted outside one and cleaned up explicitly in tearDown().
        $this->database()->table('discussions')->insert($this->rowsThroughFactory(Discussion::class, [
            ['id' => 1, 'title' => 'first', 'user_id' => 1],
            ['id' => 2, 'title' => 'second', 'user_id' => 1],
            ['id' => 3, 'title' => 'third', 'user_id' => 1],
            ['id' => 4, 'title' => 'Best red apple pie & cream', 'user_id' => 1],
            ['id' => 5, 'title' => 'fifth', 'user_id' => 1],
            ['id' => 6, 'title' => 'sixth', 'user_id' => 1],
        ]));

        $this->database()->table('posts')->insert($this->rowsThroughFactory(Post::class, [
            ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>apple season</p></t>'],
            ['id' => 2, 'discussion_id' => 1, 'number' => 2, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>My Red Apple Pie recipe</p></t>'],
            ['id' => 3, 'discussion_id' => 2, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>a pie of red apple, for the people of town</p></t>'],
            ['id' => 4, 'discussion_id' => 3, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>loved by of the people and this and that</p></t>'],
            ['id' => 5, 'discussion_id' => 4, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>nothing relevant</p></t>'],
            ['id' => 6, 'discussion_id' => 5, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>come and that, 100% salt &amp; vinegar, don\'t stop, nice work &#128077;</p></t>'],
            ['id' => 7, 'discussion_id' => 6, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>支持中文吗</p></t>'],
        ]));

        foreach ([1 => 1, 2 => 3, 3 => 4, 4 => 5, 5 => 6, 6 => 7] as $discussionId => $postId) {
            $this->database()->table('discussions')->where('id', $discussionId)->update(['first_post_id' => $postId]);
        }

        $this->database()->beginTransaction();

        $this->populateDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->database()->table('discussions')->update(['first_post_id' => null]);
        $this->database()->table('discussions')->delete();
        $this->database()->table('posts')->delete();
    }

    /**
     * @return array<string, array{string, string[]}>
     */
    public static function phrases(): array
    {
        return [
            'in a title or a post, in any case' => ['"red apple pie"', ['1', '4']],
            'in curly quotes' => ['“red apple pie”', ['1', '4']],
            'in guillemets' => ["«\u{a0}red apple pie\u{a0}»", ['1', '4']],
            'with its spaces collapsed' => ['"red   apple pie"', ['1', '4']],
            'made mostly of common words' => ['"this and that"', ['3']],
            'starting with common words' => ['"of the people"', ['3']],
            'in another order' => ['"pie apple red"', []],
            'with two phrases, both required' => ['"red apple" "recipe"', ['1']],
            'with punctuation that must match' => ['"apple for the"', []],
            'with an ampersand in a post' => ['"salt & vinegar"', ['5']],
            'with an ampersand in a title' => ['"pie & cream"', ['4']],
            'with an apostrophe' => ['"don\'t stop"', ['5']],
            'with a percent sign' => ['"100% salt"', ['5']],
            'with a percent sign that is not a wildcard' => ['"red% pie"', []],
            'with an emoji' => ['"nice work 👍"', ['5']],
            'next to another, with a comma between' => ['"red apple", "recipe"', ['1']],
            'that nobody wrote' => ['"red apple crumble"', []],
        ];
    }

    #[Test]
    #[DataProvider('phrases')]
    public function finds_a_phrase(string $query, array $expected)
    {
        $this->assertEqualsCanonicalizing($expected, $this->search($query)['ids']);
    }

    #[Test]
    #[DataProvider('phrases')]
    public function finds_a_phrase_in_cjk_mode(string $query, array $expected)
    {
        $this->enableCjkMode();

        $this->assertEqualsCanonicalizing($expected, $this->search($query)['ids']);
    }

    #[Test]
    public function finds_part_of_a_cjk_sentence_in_cjk_mode()
    {
        $this->enableCjkMode();

        $this->assertEquals(['6'], $this->search('"中文"')['ids']);
    }

    #[Test]
    public function the_phrase_is_required_next_to_other_words()
    {
        $this->assertContains('1', $this->search('recipe "red apple pie"')['ids']);
        $this->assertContains('1', $this->search('my "red apple pie"')['ids'], 'A common word finds nothing by itself.');
        $this->assertContains('4', $this->search('best "red apple" cream')['ids'], 'The words around a phrase are not one text.');
        $this->assertNotContains('2', $this->search('town "red apple pie"')['ids']);
    }

    #[Test]
    public function the_most_relevant_post_is_one_with_the_phrase()
    {
        $this->assertContains('2', $this->search('"red apple pie"')['posts']);
        $this->assertNotContains('1', $this->search('"red apple pie"')['posts']);
    }

    #[Test]
    public function whole_words_are_matched()
    {
        if ($this->database()->getDriverName() === 'sqlite') {
            return $this->markTestSkipped('SQLite searches by substring.');
        }

        $this->assertEquals([], $this->search('"red apple pi"')['ids']);
        $this->assertEquals([], $this->search('"seasons"')['ids'], 'A form of the word is not the word.');
    }

    #[Test]
    public function only_so_many_phrases_are_compared()
    {
        $phrases = implode(' ', array_map(fn (int $i): string => "\"phrase $i\"", range(1, 500)));

        $this->assertEquals([], $this->search($phrases)['ids']);
    }

    #[Test]
    public function a_phrase_longer_than_the_database_accepts_is_not_an_error()
    {
        $this->assertEquals([], $this->search('"'.implode(' ', array_map(fn (int $i): string => "word$i", range(1, 200))).'"')['ids']);
    }

    #[Test]
    #[DataProvider('emptyPhrases')]
    public function a_phrase_without_words_does_not_list_everything(string $query)
    {
        $this->assertEquals([], $this->search($query)['ids']);
    }

    public static function emptyPhrases(): array
    {
        return [['""'], ['" "'], ['"++"'], ['"']];
    }

    private function enableCjkMode(): void
    {
        // setUp() has already booted the app, so setting() would be ignored.
        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->set('search_cjk_mode', '1');
    }

    /**
     * @return array{ids: string[], posts: string[]}
     */
    private function search(string $query): array
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
                ->withQueryParams(['filter' => ['q' => $query], 'include' => 'mostRelevantPost'])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $data = json_decode($body, true);

        return ['ids' => Arr::pluck($data['data'], 'id'), 'posts' => Arr::pluck($data['included'] ?? [], 'id')];
    }
}
