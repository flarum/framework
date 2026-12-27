<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Suspend\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class UsersSchemaTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-suspend');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'suspender', 'email' => 'suspender@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'suspended', 'email' => 'suspended@machine.local', 'is_email_confirmed' => 1, 'suspended_until' => Carbon::now()->addYear()],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
                ['user_id' => 4, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['permission' => 'user.suspend', 'group_id' => Group::MODERATOR_ID],
            ],
        ]);
    }

    /** @return array{array<string, array<string, mixed>>, array<string, array<string, mixed>>} the fields and the filters */
    private function describe(int $actorId): array
    {
        $response = $this->send(
            $this->request('GET', '/api/resource-schemas/users', ['authenticatedAs' => $actorId])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $descriptor = json_decode($body, true)['data']['attributes'];

        return [array_column($descriptor['fields'], null, 'name'), array_column($descriptor['filters'], null, 'key')];
    }

    #[Test]
    public function a_suspender_gets_the_column_and_the_filter()
    {
        [$fields, $filters] = $this->describe(3);

        $this->assertArrayHasKey('column', $fields['suspendedUntil']['ui']);
        $this->assertTrue($fields['suspendedUntil']['writable']['update']);
        $this->assertSame('boolean', $filters['suspended']['kind']);
    }

    #[Test]
    public function only_an_active_suspender_gets_the_fields_and_the_filter()
    {
        foreach ([2, 4] as $actorId) {
            [$fields, $filters] = $this->describe($actorId);

            foreach (['suspendedUntil', 'suspendReason', 'suspendMessage'] as $name) {
                $this->assertArrayNotHasKey($name, $fields, "[$name] is described to user $actorId.");
            }

            $this->assertArrayNotHasKey('suspended', $filters, "The filter is described to user $actorId.");
        }
    }
}
