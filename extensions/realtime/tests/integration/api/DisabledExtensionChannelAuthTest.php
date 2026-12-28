<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration\api;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * An extension that is installed but not enabled has no visibility scopes, and
 * may have no tables.
 */
class DisabledExtensionChannelAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');
        $this->setting('flarum-realtime.index-typing-indicator', '1');
        $this->setting('flarum-realtime.index-typing-indicator-restricted', '1');
    }

    #[Test]
    #[DataProvider('channels')]
    public function its_channels_are_refused(string $channel): void
    {
        $response = $this->sendWithoutQueryingItsTables('POST', '/api/websocket/auth', [
            'authenticatedAs' => 1,
            'json' => ['channel_name' => $channel, 'socket_id' => '123.456'],
        ]);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
    }

    public static function channels(): array
    {
        return [
            'messages' => ['private-privateMessageTyping=1'],
            'messages, identified' => ['private-privateMessageTypingIdentified=1'],
            'tags' => ['private-index-typing-tag=1'],
        ];
    }

    #[Test]
    public function the_client_is_given_no_tag_channels(): void
    {
        $response = $this->sendWithoutQueryingItsTables('GET', '/api', ['authenticatedAs' => 1]);
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([], $body['data']['attributes']['flarum-realtime.index-typing-tags']);
    }

    /**
     * The tables exist once another test has enabled the extension, so the
     * response alone doesn't show that they were left alone.
     */
    private function sendWithoutQueryingItsTables(string $method, string $path, array $options): ResponseInterface
    {
        $this->app();
        $this->database()->enableQueryLog();

        $response = $this->send($this->request($method, $path, $options));

        $queries = array_column($this->database()->getQueryLog(), 'query');
        $this->assertNotEmpty($queries);
        $this->assertSame([], array_values(preg_grep('/(dialogs|tags)\b/', $queries)));

        return $response;
    }
}
