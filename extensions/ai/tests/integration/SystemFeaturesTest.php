<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Ai\Tests\integration;

use Flarum\Ai\Ai;
use Flarum\Ai\Exception\LimitReachedException;
use Flarum\Ai\Exception\LimitType;
use Flarum\Ai\Extend\Ai as AiExtender;
use Flarum\Ai\Testing\InteractsWithAi;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;

use function Laravel\Ai\agent;

/**
 * Features registered with `systemFeature()`, which only the forum itself
 * uses: no permission, and never offered to or called for a member or guest.
 */
class SystemFeaturesTest extends TestCase
{
    use InteractsWithAi;
    use RetrievesAuthorizedUsers;

    protected const SYSTEM = 'test-ext.spam_check';
    protected const MEMBER = 'test-ext.writer';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-ai');
        $this->extend(
            (new AiExtender())
                ->feature(self::MEMBER, 'test-ext.writer_label')
                ->systemFeature(self::SYSTEM, 'test-ext.spam_check_label', 'test-ext.spam_check_help')
        );

        $this->prepareDatabase([
            'users' => [$this->normalUser()],
        ]);

        $this->aiConnection('claude', ['driver' => 'anthropic', 'url' => 'https://api.anthropic.test/v1']);
        $this->enableAiFeature(self::SYSTEM);
        $this->enableAiFeature(self::MEMBER);
        $this->grantAiFeature(self::MEMBER, Group::GUEST_ID);
        // A permission granted for it anyway, as an admin could have before
        // its extension made it a system feature, changes nothing.
        $this->grantAiFeature(self::SYSTEM, Group::GUEST_ID);
    }

    protected function ai(): Ai
    {
        $ai = $this->app()->getContainer()->make(Ai::class);

        Http::fake(['*.test/*' => Http::response([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-test',
            'content' => [['type' => 'text', 'text' => 'Hi']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 12, 'output_tokens' => 5],
        ])]);

        return $ai;
    }

    protected function user(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    #[Test]
    public function the_forum_calls_it_and_the_call_is_recorded(): void
    {
        $ai = $this->ai();

        $this->assertTrue($ai->feature(self::SYSTEM)->asSystem()->available());

        $ai->feature(self::SYSTEM)->asSystem()->prompt(agent('Be brief'), 'Hello');
        $ai->feature(self::SYSTEM)->asSystem()->queue(agent('Be brief'), 'Hello');

        $usage = $this->database()->table('ai_usage')->get(['feature', 'actor', 'user_id'])->map(fn ($row): array => (array) $row)->all();

        $this->assertSame(array_fill(0, 2, ['feature' => self::SYSTEM, 'actor' => 'system', 'user_id' => null]), $usage);
    }

    #[Test]
    public function it_cannot_be_called_for_a_member_or_guest(): void
    {
        $ai = $this->ai();

        foreach ([$this->user(1), $this->user(2), new Guest()] as $actor) {
            try {
                $ai->feature(self::SYSTEM)->as($actor);
                $this->fail('A system feature should refuse a call for '.($actor->username ?? 'a guest').'.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('asSystem()', $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function members_and_guests_are_never_offered_it(): void
    {
        $ai = $this->ai();

        $this->assertSame([self::MEMBER], $ai->availableTo($this->user(1)), 'Not even to an admin.');
        $this->assertSame([self::MEMBER], $ai->availableTo($this->user(2)));
        $this->assertSame([self::MEMBER], $ai->availableTo(new Guest()));

        $forum = fn (?int $actor) => json_decode((string) $this->send($this->request('GET', '/api', $actor ? ['authenticatedAs' => $actor] : []))->getBody(), true)['data']['attributes']['aiFeatures'];

        $this->assertSame([self::MEMBER], $forum(1));
        $this->assertSame([self::MEMBER], $forum(null));
    }

    #[Test]
    public function its_daily_limit_still_applies(): void
    {
        $this->enableAiFeature(self::SYSTEM, ['daily_tokens' => 10]);

        $ai = $this->ai();
        $ai->feature(self::SYSTEM)->asSystem()->prompt(agent('Be brief'), 'Hello');

        try {
            $ai->feature(self::SYSTEM)->asSystem()->prompt(agent('Be brief'), 'Hello');
            $this->fail('The feature\'s daily limit should have stopped the call.');
        } catch (LimitReachedException $e) {
            $this->assertSame(LimitType::Feature, $e->limit);
        }
    }

    #[Test]
    public function the_admin_page_lists_it_without_a_permission(): void
    {
        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertSame(1, preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches));
        $features = array_column(json_decode(html_entity_decode($matches[1]), true)['flarum-ai']['features'], null, 'key');

        $this->assertSame([
            'key' => self::SYSTEM,
            'label' => 'test-ext.spam_check_label',
            'description' => 'test-ext.spam_check_help',
            'extension' => null,
            'permission' => null,
            'system' => true,
        ], $features[self::SYSTEM]);
        $this->assertSame('ai.feature.'.self::MEMBER, $features[self::MEMBER]['permission']);
        $this->assertFalse($features[self::MEMBER]['system']);
    }

    #[Test]
    public function its_key_is_checked_when_registered(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AiExtender())->systemFeature('NoDot', 'label');
    }
}
