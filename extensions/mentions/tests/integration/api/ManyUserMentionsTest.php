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
use Flarum\Extend;
use Flarum\Formatter\Formatter;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use s9e\TextFormatter\Parser;

/**
 * Resolving @mentions must not scan the whole mentioned-users collection once
 * per mention: that is O(N^2) in the number of distinct users mentioned, and a
 * single post can carry thousands of mentions. The reads of the users' names
 * are counted, as timings of a few milliseconds are too noisy to compare.
 */
class ManyUserMentionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-mentions');

        // Runs after the extension's own callback, which loads the users.
        $this->extend(
            (new Extend\Formatter())->parse(function (Parser $parser, mixed $context, string $text): string {
                $parser->registeredVars['mentions']['users'] = $parser->registeredVars['mentions']['users']->map(
                    fn (User $user): User => (new NameReadCountingUser())->newFromBuilder($user->getAttributes())
                );

                return $text;
            })
        );

        $users = [$this->normalUser()];
        for ($i = 100; $i < 100 + self::USER_COUNT; $i++) {
            $users[] = ['id' => $i, 'username' => "mentionee$i", 'email' => "mentionee$i@machine.local", 'is_email_confirmed' => 1];
        }

        $this->prepareDatabase([
            User::class => $users,
            Discussion::class => [
                ['id' => 1, 'title' => __CLASS__, 'created_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t></t>'],
            ],
        ]);

        $this->setting('flarum-mentions.allow_username_format', '1');
    }

    private const int USER_COUNT = 100;

    private function mentionText(int $count): string
    {
        $parts = [];
        for ($i = 100; $i < 100 + $count; $i++) {
            $parts[] = "@mentionee$i";
        }

        return implode(' ', $parts);
    }

    private function countNameReads(int $count): int
    {
        /** @var Formatter $formatter */
        $formatter = $this->app()->getContainer()->make(Formatter::class);
        $post = Post::query()->find(1);
        $actor = User::query()->find(2);

        NameReadCountingUser::$reads = 0;
        $xml = $formatter->parse($this->mentionText($count), $post, $actor);

        // Every mention must actually resolve to a USERMENTION tag, or a run
        // that silently stopped resolving would pass for reading few names.
        $this->assertSame($count, substr_count($xml, '<USERMENTION'), "expected $count resolved mentions");

        return NameReadCountingUser::$reads;
    }

    #[Test]
    public function resolution_scales_linearly_with_mention_count()
    {
        $half = $this->countNameReads(self::USER_COUNT / 2);
        $full = $this->countNameReads(self::USER_COUNT);

        $this->assertGreaterThanOrEqual(self::USER_COUNT / 2, $half, 'The reads were not counted.');

        // Doubling the mentions doubles the reads of an indexed lookup, and
        // takes a scan per mention about four times as many.
        $this->assertLessThan(
            $half * 3,
            $full,
            sprintf('resolving %d mentions read %d names vs %d for %d — that is superlinear, i.e. the O(N^2) scan', self::USER_COUNT, $full, $half, self::USER_COUNT / 2)
        );
    }
}

class NameReadCountingUser extends User
{
    public static int $reads = 0;

    public function getAttribute($key)
    {
        if ($key === 'username') {
            self::$reads++;
        }

        return parent::getAttribute($key);
    }
}
