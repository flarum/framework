<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

use Flarum\Api\Resource\PostResource;
use Flarum\Api\Resource\UserResource;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;

class ShowTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    private function show(string $type, ?int $actorId = null): ResponseInterface
    {
        return $this->send(
            $this->request('GET', '/api/resource-schemas/'.rawurlencode($type), $actorId ? ['authenticatedAs' => $actorId] : [])
        );
    }

    #[Test]
    #[TestWith([true, false, 200])]
    #[TestWith([false, true, 200])]
    #[TestWith([false, false, 403])]
    public function a_resource_is_described_to_an_actor_who_may_list_or_create_it(bool $list, bool $create, int $status)
    {
        $this->setting('allow_sign_up', $create);
        $this->app();

        if (! $list) {
            $this->database()->table('group_permission')->where(['permission' => 'searchUsers', 'group_id' => Group::MEMBER_ID])->delete();
        }

        $response = $this->show('users', 2);
        $body = (string) $response->getBody();

        $this->assertSame($status, $response->getStatusCode(), $body);

        if ($status === 200) {
            $data = json_decode($body, true)['data'];

            $this->assertSame(['resource-schemas', 'users'], [$data['type'], $data['id']]);
            $this->assertSame(['list' => $list, 'create' => $create], $data['attributes']['capabilities']);
        }
    }

    #[Test]
    public function an_extension_can_make_the_resource_of_another_describable()
    {
        $this->extend((new Extend\ApiResource(PostResource::class))->describable());

        $this->assertSame(200, $this->show('posts', 1)->getStatusCode());
    }

    #[Test]
    public function a_type_that_is_unknown_or_not_describable_is_not_found()
    {
        foreach (['nope', 'discussions', UserResource::class] as $type) {
            $this->assertSame(404, $this->show($type, 1)->getStatusCode(), $type);
        }
    }

    #[Test]
    public function a_guest_cannot_find_out_which_types_exist()
    {
        // In debug mode the error holds a stack trace.
        $this->config('debug', false);

        $expected = (string) $this->show('nope')->getBody();

        foreach (['nope', 'users', 'discussions', UserResource::class] as $type) {
            $response = $this->show($type);

            $this->assertSame(401, $response->getStatusCode(), $type);
            $this->assertSame($expected, (string) $response->getBody(), $type);
        }
    }
}
