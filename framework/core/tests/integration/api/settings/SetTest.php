<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\settings;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class SetTest extends TestCase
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
            ],
        ]);
    }

    #[Test]
    public function settings_cant_be_updated_by_user()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 2,
                'json' => [
                    'hello' => 'world',
                ],
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertNotEquals('world', $this->app->getContainer()->make('flarum.settings')->get('hello'));
    }

    #[Test]
    public function settings_can_be_updated_by_admin()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'hello' => 'world',
                ],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals('world', $this->app->getContainer()->make('flarum.settings')->get('hello'));
    }

    #[Test]
    public function max_setting_length_validated()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'hello' => str_repeat('a', 66000),
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function max_setting_length_validated_for_dotted_keys()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'acme-ext.hello' => str_repeat('a', 66000),
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function theme_primary_color_rejects_less_import()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'theme_primary_color' => "#4D698E;@import (inline) '/etc/passwd';",
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertNotEquals(
            "#4D698E;@import (inline) '/etc/passwd';",
            $this->app->getContainer()->make('flarum.settings')->get('theme_primary_color')
        );
    }

    /**
     * The companion to the two rejection tests: refusing a directive in a
     * colour field must not cost us ordinary colours, which is the only thing
     * these settings are actually for.
     */
    #[Test]
    public function theme_primary_color_accepts_an_ordinary_colour()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'theme_primary_color' => '#4D698E',
                ],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(
            '#4D698E',
            $this->app->getContainer()->make('flarum.settings')->get('theme_primary_color')
        );
    }

    #[Test]
    public function theme_secondary_color_rejects_less_import()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'theme_secondary_color' => "#4D698E;@import (inline) '/etc/passwd';",
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertNotEquals(
            "#4D698E;@import (inline) '/etc/passwd';",
            $this->app->getContainer()->make('flarum.settings')->get('theme_secondary_color')
        );
    }

    #[Test]
    public function theme_primary_color_rejects_data_uri()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'theme_primary_color' => "#4D698E;background:data-uri('/etc/passwd');",
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
    }
}
