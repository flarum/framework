<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Notification\UnsubscribeToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;
use s9e\TextFormatter\Configurator;

class UnsubscribeTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase(['users' => [$this->normalUser()]]);

        // The messages are written in Markdown, which flarum/markdown provides.
        $this->extend(
            (new Extend\Formatter)->configure(function (Configurator $configurator): void {
                $configurator->Litedown;
            })
        );
    }

    private function token(bool $used = false): string
    {
        $this->app();

        $token = UnsubscribeToken::generate(2, 'newPost');
        $token->unsubscribed_at = $used ? Carbon::now() : null;
        $token->save();

        return $token->token;
    }

    private function page(string $token): string
    {
        $response = $this->send($this->request('GET', '/notifications/unsubscribe/2/'.$token));

        $this->assertEquals(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    private function assertErrorPage(string $html): void
    {
        $this->assertStringNotContainsString('core.views.', $html);
        $this->assertMatchesRegularExpression('#<title>\s*Invalid Unsubscribe Link - #', $html);
        $this->assertStringContainsString('<h2>Invalid Unsubscribe Link</h2>', $html);
        $this->assertMatchesRegularExpression('#<a href="[^"]+/settings"[^>]*>check your settings</a>#', $html);
        $this->assertStringNotContainsString('[check your settings]', $html);
    }

    #[Test]
    public function invalid_link_shows_a_title_and_a_link_to_the_settings(): void
    {
        $this->assertErrorPage($this->page('invalid-token'));
    }

    #[Test]
    public function used_link_shows_a_title_and_a_link_to_the_settings(): void
    {
        $this->assertErrorPage($this->page($this->token(used: true)));
    }

    #[Test]
    public function forum_title_is_escaped_on_the_error_page(): void
    {
        $this->setting('forum_title', 'Fish <b>&</b> Chips');

        $html = $this->page('invalid-token');

        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('email notifications from Fish &lt;b&gt;&amp;&lt;/b&gt; Chips', $html);
    }

    #[Test]
    public function forum_title_is_escaped_on_the_confirmation_page(): void
    {
        $this->setting('forum_title', 'Fish <b>&</b> Chips');

        $html = $this->page($this->token());

        $this->assertStringContainsString('<h2>Unsubscribe Confirmation</h2>', $html);
        $this->assertStringNotContainsString('core.views.', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('email notifications from Fish &lt;b&gt;&amp;&lt;/b&gt; Chips', $html);
    }
}
