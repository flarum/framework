<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialog_messages;

use Carbon\Carbon;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * The length limit counts characters, but MySQL's TEXT holds 65,535 bytes:
 * CJK characters take 3 bytes each, and formatting adds markup.
 */
class LongContentTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int LENGTH = 60000;

    private const int LINKS = 5000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice'],
                ['id' => 4, 'username' => 'bob'],
            ],
            Dialog::class => [
                ['id' => 102, 'type' => 'direct', 'first_message_id' => 102, 'last_message_id' => 102, 'last_message_at' => Carbon::now()],
            ],
            DialogMessage::class => [
                ['id' => 102, 'dialog_id' => 102, 'user_id' => 3, 'content' => '<t><p>Hi Bob</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subHour()],
            ],
            'dialog_user' => [
                ['dialog_id' => 102, 'user_id' => 3, 'joined_at' => Carbon::now()],
                ['dialog_id' => 102, 'user_id' => 4, 'joined_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function a_new_message_longer_than_64_kb_is_stored_whole(): void
    {
        $response = $this->send($this->request('POST', '/api/dialog-messages', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'dialog-messages', 'attributes' => [
                'content' => str_repeat('漢', self::LENGTH),
                'users' => [['id' => 4]],
            ]]],
        ]));
        $body = $response->getBody()->getContents();

        $this->assertEquals(201, $response->getStatusCode(), substr($body, 0, 1000));

        $this->assertStoredWhole((int) json_decode($body, true)['data']['id'], '漢', self::LENGTH);
    }

    #[Test]
    public function a_message_under_64_kb_whose_formatted_xml_is_over_is_stored_whole(): void
    {
        $content = str_repeat('http://a.co ', self::LINKS);

        $this->assertLessThan(65535, strlen($content));

        $response = $this->send($this->request('POST', '/api/dialog-messages', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'dialog-messages', 'attributes' => [
                'content' => $content,
                'users' => [['id' => 4]],
            ]]],
        ]));
        $body = $response->getBody()->getContents();

        $this->assertEquals(201, $response->getStatusCode(), substr($body, 0, 1000));

        $this->assertStoredWhole((int) json_decode($body, true)['data']['id'], '<a href="http://a.co"', self::LINKS);
    }

    #[Test]
    public function an_edit_longer_than_64_kb_is_stored_whole(): void
    {
        $response = $this->send($this->request('PATCH', '/api/dialog-messages/102', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'dialog-messages', 'id' => '102', 'attributes' => [
                'content' => str_repeat('字', self::LENGTH),
            ]]],
        ]));

        $this->assertEquals(200, $response->getStatusCode(), substr($response->getBody()->getContents(), 0, 1000));

        $this->assertStoredWhole(102, '字', self::LENGTH);
    }

    private function assertStoredWhole(int $id, string $needle, int $count): void
    {
        $xml = $this->database()->table('dialog_messages')->where('id', $id)->value('content');

        $this->assertGreaterThan(65535, strlen($xml));
        $this->assertMatchesRegularExpression('~</[rt]>$~', $xml);

        $response = $this->send($this->request('GET', '/api/dialog-messages/'.$id, ['authenticatedAs' => 4]));

        $this->assertEquals(200, $response->getStatusCode());

        $html = json_decode($response->getBody()->getContents(), true)['data']['attributes']['contentHtml'];

        $this->assertSame($count, mb_substr_count($html, $needle));
    }
}
