<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\forum;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;

class ShowTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ]
        ]);
    }

    #[Test]
    public function guest_user_does_not_see_actor_relationship()
    {
        $response = $this->send(
            $this->request('GET', '/api')
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('actor', Arr::get($json, 'data.relationships'));
        $this->assertNull(Arr::get($json, 'data.relationships.actor.data'));
    }

    #[Test]
    public function normal_user_sees_most_information()
    {
        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertEquals(true, Arr::get($json, 'data.attributes.debug'));
        $this->assertEquals('http://localhost', Arr::get($json, 'data.attributes.baseUrl'));
        $this->assertEquals('http://localhost/api', Arr::get($json, 'data.attributes.apiUrl'));

        $this->assertArrayNotHasKey('adminUrl', Arr::get($json, 'data.attributes'));
        $this->assertArrayHasKey('actor', Arr::get($json, 'data.relationships'));
        $this->assertEquals(2, Arr::get($json, 'data.relationships.actor.data.id'));
    }

    #[Test]
    public function admin_user_sees_even_more()
    {
        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertEquals(true, Arr::get($json, 'data.attributes.debug'));
        $this->assertEquals('http://localhost', Arr::get($json, 'data.attributes.baseUrl'));
        $this->assertEquals('http://localhost/api', Arr::get($json, 'data.attributes.apiUrl'));
        $this->assertEquals('http://localhost/admin', Arr::get($json, 'data.attributes.adminUrl'));
    }

    #[Test]
    public function allow_sign_up_is_serialized_as_boolean()
    {
        /** @var \Flarum\Settings\SettingsRepositoryInterface $settings */
        $settings = $this->app()->getContainer()->make(\Flarum\Settings\SettingsRepositoryInterface::class);

        $settings->set('allow_sign_up', '1');

        $json = json_decode($this->send($this->request('GET', '/api'))->getBody()->getContents(), true);
        $this->assertSame(true, Arr::get($json, 'data.attributes.allowSignUp'));

        $settings->set('allow_sign_up', '0');

        $json = json_decode($this->send($this->request('GET', '/api'))->getBody()->getContents(), true);
        $this->assertSame(false, Arr::get($json, 'data.attributes.allowSignUp'));
    }

    #[Test]
    public function admin_can_load_forum_without_mail_driver_setting()
    {
        $this->setting('mail_driver', null);

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $json = json_decode($body, true);
        $this->assertFalse(Arr::get($json, 'data.attributes.mailDriverSupportsBounceReporting'));
    }

    #[Test]
    public function shows_the_color_schemes_users_can_choose()
    {
        $this->setting('color_scheme', 'light');
        $this->setting('disabled_color_schemes', '["dark"]');

        $attributes = json_decode($this->send($this->request('GET', '/api'))->getBody()->getContents(), true)['data']['attributes'];

        $this->assertSame('light', $attributes['colorScheme']);
        $this->assertTrue($attributes['allowUserColorScheme']);
        $this->assertSame(['dark', 'auto'], $attributes['disabledColorSchemes']);
    }
}
