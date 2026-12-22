<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\middleware;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\EmailToken;
use Flarum\User\User;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * Throttlers read the parsed body, and the API resources fall back to decoding
 * the raw one. Both have to see the same thing, whatever the request says its
 * body is.
 */
class ParseJsonBodyTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => __CLASS__, 'created_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Original</p></t>'],
            ],
        ]);
    }

    public static function contentTypes(): array
    {
        return [
            'JSON:API' => ['application/vnd.api+json'],
            'upper case' => ['APPLICATION/JSON'],
            'plain text' => ['text/plain'],
            'binary' => ['application/octet-stream'],
            'form' => ['application/x-www-form-urlencoded'],
            'multipart' => ['multipart/form-data; boundary=x'],
            'none' => [null],
        ];
    }

    private function patch(string $path, ?string $contentType, array $body): ResponseInterface
    {
        $request = $this->request('PATCH', $path, ['authenticatedAs' => 2])
            ->withBody((new StreamFactory())->createStream(json_encode($body)));

        return $this->send($contentType === null ? $request : $request->withHeader('Content-Type', $contentType));
    }

    #[Test]
    #[DataProvider('contentTypes')]
    public function editing_a_post_is_throttled_whatever_the_content_type(?string $contentType): void
    {
        $response = $this->patch('/api/posts/1', $contentType, [
            'data' => ['type' => 'posts', 'id' => '1', 'attributes' => ['content' => 'Edited']],
        ]);

        $this->assertEquals(429, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    #[DataProvider('contentTypes')]
    public function changing_email_is_throttled_whatever_the_content_type(?string $contentType): void
    {
        foreach (['one@machine.local' => 200, 'two@machine.local' => 429] as $email => $status) {
            $response = $this->patch('/api/users/2', $contentType, [
                'data' => ['type' => 'users', 'id' => '2', 'attributes' => ['email' => $email]],
                'meta' => ['password' => 'too-obscure'],
            ]);

            $this->assertEquals($status, $response->getStatusCode(), (string) $response->getBody());
        }

        $this->assertEquals(['one@machine.local'], EmailToken::query()->where('user_id', 2)->pluck('email')->all());
    }

    #[Test]
    public function a_json_scalar_is_refused_as_an_invalid_document(): void
    {
        foreach (['0', '5', '"text"'] as $json) {
            $request = $this->request('PATCH', '/api/posts/1', ['authenticatedAs' => 2])
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream($json));

            $this->assertEquals(400, $this->send($request)->getStatusCode(), $json);
        }
    }
}
