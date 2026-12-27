<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\settings;

use Flarum\Extend;
use Flarum\Settings\SettingsValidator;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->assertEquals(
            '/data/attributes/acme-ext.hello',
            json_decode((string) $response->getBody(), true)['errors'][0]['source']['pointer']
        );
        $this->assertNull($this->app->getContainer()->make('flarum.settings')->get('acme-ext.hello'));
    }

    #[Test]
    public function dotted_setting_can_be_updated_by_admin()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'acme-ext.hello' => 'world',
                ],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals('world', $this->app->getContainer()->make('flarum.settings')->get('acme-ext.hello'));
    }

    public static function extensionRuleConfigurations(): array
    {
        return [
            'rules added before the existing ones' => ['prepend'],
            'rules merged after the existing ones' => ['merge'],
            'rules appended' => ['append'],
        ];
    }

    private function extendWithRule(string $key, array $rule, string $how): void
    {
        $this->extend((new Extend\Validator(SettingsValidator::class))->configure(function ($flarumValidator, $validator) use ($key, $rule, $how): void {
            $rules = [$key => $rule];

            match ($how) {
                'prepend' => $validator->setRules($rules + $validator->getRules()),
                'merge' => $validator->setRules(array_merge($validator->getRules(), $rules)),
                'append' => $validator->appendRules($rules),
            };
        }));
    }

    #[Test]
    #[DataProvider('extensionRuleConfigurations')]
    public function extension_rules_apply_to_dotted_keys(string $how)
    {
        $this->extendWithRule('acme-ext\.limit', ['integer'], $how);

        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'acme-ext.limit' => 'abc',
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertNull($this->app->getContainer()->make('flarum.settings')->get('acme-ext.limit'));
    }

    #[Test]
    #[DataProvider('extensionRuleConfigurations')]
    public function max_setting_length_still_applies_to_dotted_keys_with_extension_rules(string $how)
    {
        $this->extendWithRule('acme-ext\.text', ['string'], $how);

        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'acme-ext.text' => str_repeat('a', 66000),
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertStringContainsString('65000', (string) $response->getBody());
    }

    public static function numericRuleKeys(): array
    {
        return [
            'dotted key, rules added before the existing ones' => ['acme-ext.ttl', 'prepend'],
            'dotted key, rules merged after the existing ones' => ['acme-ext.ttl', 'merge'],
            'dotted key, rules appended' => ['acme-ext.ttl', 'append'],
            'plain key, rules appended' => ['acme_ext_ttl', 'append'],
        ];
    }

    #[Test]
    #[DataProvider('numericRuleKeys')]
    public function max_setting_length_does_not_cap_numeric_values(string $key, string $how)
    {
        $this->extendWithRule(str_replace('.', '\.', $key), ['integer'], $how);

        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    $key => '86400',
                ],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals('86400', $this->app->getContainer()->make('flarum.settings')->get($key));
    }

    #[Test]
    public function numeric_setting_keys_keep_their_rules_alongside_dotted_keys()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'acme-ext.hello' => 'world',
                    '42' => str_repeat('a', 66000),
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertEquals(
            '/data/attributes/42',
            json_decode((string) $response->getBody(), true)['errors'][0]['source']['pointer']
        );
        $this->assertNull($this->app->getContainer()->make('flarum.settings')->get('42'));
    }

    #[Test]
    public function max_setting_length_applies_to_whitespace_only_values()
    {
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'acme-ext.hello' => str_repeat(' ', 66000),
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

    /**
     * An empty value means the default, and the Advanced page sends one for
     * fields nobody has filled in, whichever setting is being changed.
     */
    #[Test]
    #[DataProvider('numberSettings')]
    public function number_settings_accept_a_whole_number_in_range_or_nothing(string $key, string $lowest)
    {
        foreach ([$lowest, '5000', ''] as $value) {
            $this->assertEquals(204, $this->saveSetting($key, $value), "$key should accept '$value'");
            $this->assertSame($value, $this->app->getContainer()->make('flarum.settings')->get($key));
        }
    }

    #[Test]
    #[DataProvider('numberSettings')]
    public function number_settings_refuse_anything_else(string $key, string $lowest)
    {
        foreach ([(string) ($lowest - 1), '-5', '0.5', '40.5', 'abc'] as $value) {
            $this->assertEquals(422, $this->saveSetting($key, $value), "$key should refuse '$value'");
            $this->assertNull($this->app->getContainer()->make('flarum.settings')->get($key));
        }
    }

    /**
     * Beyond these, dates before the year 0 and overflowing cookie lifetimes
     * fail every request, so the setting couldn't be changed back.
     */
    #[Test]
    public function session_lengths_are_limited_to_a_hundred_years()
    {
        foreach (['session.lifetime' => 52560000, 'session.tokens.session' => 3153600000] as $key => $longest) {
            $this->assertEquals(204, $this->saveSetting($key, (string) $longest));
            $this->assertEquals(422, $this->saveSetting($key, (string) ($longest + 1)));
        }
    }

    public static function numberSettings(): array
    {
        return [
            'session length' => ['session.lifetime', '1'],
            'sign-in length' => ['session.tokens.session', '0'],
            'length of a token type an extension adds' => ['session.tokens.acme', '0'],
            'job retries' => ['database-queue.retries', '1'],
            'worker memory' => ['database-queue.memory', '32'],
            'job timeout' => ['database-queue.timeout', '1'],
            'rest between jobs' => ['database-queue.rest', '0'],
            'backoff' => ['database-queue.backoff', '0'],
        ];
    }

    private function saveSetting(string $key, string $value): int
    {
        return $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [$key => $value],
            ])
        )->getStatusCode();
    }
}
