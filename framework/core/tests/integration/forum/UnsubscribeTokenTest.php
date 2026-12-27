<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Extend;
use Flarum\Notification\UnsubscribeToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class UnsubscribeTokenTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const string FIRST_TOKEN = 'abcdefghijklmnopqrstuvwxyzabcdefghijklmnopqrstuvwxyzabcdefgh';
    private const string SECOND_TOKEN = '123abcdefghijklmnopqrstuvwxyzabcdefghijklmnopqrstuvwxyzabcde';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\User())
                ->registerPreference('notify_first_email', 'boolval', true)
                ->registerPreference('notify_second_email', 'boolval', true)
        );

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            UnsubscribeToken::class => [
                ['id' => 1, 'user_id' => 2, 'email_type' => 'first', 'token' => self::FIRST_TOKEN],
                ['id' => 2, 'user_id' => 2, 'email_type' => 'second', 'token' => self::SECOND_TOKEN],
            ],
        ]);
    }

    private function confirm(mixed $userId, mixed $token): ResponseInterface
    {
        return $this->send(
            $this->requestWithCsrfToken(
                $this->request('POST', '/notifications/unsubscribe/confirm', [
                    'json' => ['userId' => $userId, 'token' => $token],
                ])
            )
        );
    }

    /**
     * @return array<string, bool>
     */
    private function used(): array
    {
        return UnsubscribeToken::query()->orderBy('id')->get()
            ->mapWithKeys(fn (UnsubscribeToken $token): array => [$token->email_type => $token->unsubscribed_at !== null])
            ->all();
    }

    private function recipient(): User
    {
        return User::query()->findOrFail(2);
    }

    #[Test]
    #[DataProvider('validUserIds')]
    public function the_emailed_token_unsubscribes_from_its_own_type_only(int|string $userId)
    {
        $response = $this->confirm($userId, self::FIRST_TOKEN);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(['first' => true, 'second' => false], $this->used());
        $this->assertFalse($this->recipient()->shouldEmail('first'));
        $this->assertTrue($this->recipient()->shouldEmail('second'));
    }

    public static function validUserIds(): array
    {
        return [
            'as the confirmation form posts it' => ['2'],
            'as a JSON number' => [2],
        ];
    }

    #[Test]
    #[DataProvider('invalidTokens')]
    public function an_invalid_token_changes_nothing(mixed $token)
    {
        $response = $this->confirm(2, $token);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(['first' => false, 'second' => false], $this->used());
        $this->assertTrue($this->recipient()->shouldEmail('first'));
        $this->assertTrue($this->recipient()->shouldEmail('second'));
    }

    public static function invalidTokens(): array
    {
        return [
            'zero' => [0],
            'integer' => [123],
            'float' => [123.5],
            'false' => [false],
            'true' => [true],
            'null' => [null],
            'array' => [[self::FIRST_TOKEN]],
            'empty array' => [[]],
            'numeric string' => ['0'],
            'empty string' => [''],
            'another string' => ['nope'],
        ];
    }
}
