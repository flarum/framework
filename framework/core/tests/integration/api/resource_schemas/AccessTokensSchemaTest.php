<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

require_once __DIR__.'/PinsDescriptorFixture.php';

class AccessTokensSchemaTest extends TestCase
{
    use PinsDescriptorFixture;
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'moderateAccessTokens'],
            ],
            AccessToken::class => [
                ['id' => 1, 'token' => 'a', 'user_id' => 1, 'type' => 'session_remember', 'last_activity_at' => Carbon::now()],
                ['id' => 2, 'token' => 'b', 'user_id' => 2, 'type' => 'session', 'last_activity_at' => Carbon::parse('2021-01-05')],
                ['id' => 3, 'token' => 'c', 'user_id' => 2, 'type' => 'developer', 'last_activity_at' => Carbon::parse('2021-01-04')],
            ],
        ]);
    }

    private function list(ServerRequestInterface $request, array $query = []): array
    {
        $response = $this->send($request->withQueryParams($query));

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        return json_decode($body, true)['data'];
    }

    #[Test]
    public function descriptor_matches_the_js_fixture()
    {
        $this->assertDescriptorFixture('access-tokens');
    }

    #[Test]
    public function only_a_moderator_gets_the_user_filter_and_nobody_the_token_field()
    {
        foreach ([2 => ['type'], 3 => ['user', 'type']] as $actorId => $filters) {
            $descriptor = $this->describe('access-tokens', $actorId);

            $this->assertSame($filters, array_column($descriptor['filters'], 'key'));
            $this->assertArrayNotHasKey('token', $descriptor['fields']);
        }
    }

    #[Test]
    public function the_list_sorts_by_last_activity_and_has_the_type()
    {
        $tokens = $this->list(
            $this->request('GET', '/api/access-tokens', ['authenticatedAs' => 1]),
            ['sort' => '-lastActivityAt', 'filter' => ['user' => 2]]
        );

        $this->assertSame(['2', '3'], array_column($tokens, 'id'));
        $this->assertSame('session', $tokens[0]['attributes']['type']);
    }

    #[Test]
    public function every_token_but_the_current_session_can_be_deleted()
    {
        $tokens = array_column($this->list($this->request('GET', '/api/access-tokens', ['authenticatedAs' => 1])), 'attributes');

        $this->assertCount(4, $tokens);

        foreach ($tokens as $token) {
            $this->assertSame(! $token['isCurrent'], $token['canDelete']);
        }
    }

    #[Test]
    public function a_token_sent_in_a_header_can_delete_itself()
    {
        $tokens = $this->list($this->request('GET', '/api/access-tokens')->withHeader('Authorization', 'Token a'));
        $token = array_column($tokens, 'attributes', 'id')[1];

        $this->assertTrue($token['isCurrent']);
        $this->assertTrue($token['canDelete']);
    }
}
