<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Exception;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Schema\Boolean;
use Flarum\Extend;
use Flarum\Extension\ExtensionManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ConditionalTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    #[Test]
    public function conditional_works_if_condition_is_primitive_true()
    {
        $this->extend(
            (new Extend\Conditional())
                ->when(true, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_not_work_if_condition_is_primitive_false()
    {
        $this->extend(
            (new Extend\Conditional())
                ->when(false, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_works_if_condition_is_callable_true()
    {
        $this->extend(
            (new Extend\Conditional())
                ->when(fn (): bool => true, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_not_work_if_condition_is_callable_false()
    {
        $this->extend(
            (new Extend\Conditional())
                ->when(fn (): bool => false, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_injects_dependencies_to_condition_callable()
    {
        $this->expectNotToPerformAssertions();

        $this->extend(
            (new Extend\Conditional())
                ->when(function (?ExtensionManager $extensions): void {
                    if (! $extensions) {
                        throw new Exception('ExtensionManager not injected');
                    }
                }, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();
    }

    #[Test]
    public function conditional_disabled_extension_not_enabled_applies_invokable_class()
    {
        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionDisabled('flarum-dummy-extension', TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_disabled_extension_enabled_does_not_apply_invokable_class()
    {
        $this->extension('flarum-tags');

        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionDisabled('flarum-tags', TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($body = $response->getBody()->getContents(), true);

        $this->assertArrayHasKey('data', $payload, $body);
        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_enabled_extension_disabled_does_not_apply_invokable_class()
    {
        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionEnabled('flarum-dummy-extension', TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_enabled_extension_enabled_applies_invokable_class()
    {
        $this->extension('flarum-tags');
        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionEnabled('flarum-tags', TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($body = $response->getBody()->getContents(), true);

        $this->assertArrayHasKey('data', $payload, $body);
        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_enabled_extensions_all_enabled_applies_invokable_class()
    {
        $this->extension('flarum-tags', 'flarum-likes');

        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionsEnabled(['flarum-tags', 'flarum-likes'], TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($body = $response->getBody()->getContents(), true);

        $this->assertArrayHasKey('data', $payload, $body);
        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_enabled_extensions_some_disabled_does_not_apply_invokable_class()
    {
        $this->extension('flarum-tags');

        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionsEnabled(['flarum-tags', 'flarum-dummy-extension'], TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($body = $response->getBody()->getContents(), true);

        $this->assertArrayHasKey('data', $payload, $body);
        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_disabled_extensions_all_disabled_applies_invokable_class()
    {
        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionsDisabled(['flarum-dummy-extension', 'flarum-other-dummy-extension'], TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($body = $response->getBody()->getContents(), true);

        $this->assertArrayHasKey('data', $payload, $body);
        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_disabled_extensions_some_enabled_does_not_apply_invokable_class()
    {
        $this->extension('flarum-tags');

        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionsDisabled(['flarum-tags', 'flarum-dummy-extension'], TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($body = $response->getBody()->getContents(), true);

        $this->assertArrayHasKey('data', $payload, $body);
        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_not_instantiate_extender_if_condition_is_false_using_callable()
    {
        $this->extend(
            (new Extend\Conditional())
                ->when(false, TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_instantiate_extender_if_condition_is_true_using_callable()
    {
        $this->extend(
            (new Extend\Conditional())
                ->when(true, TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_not_instantiate_extender_if_condition_is_false_using_callback()
    {
        $this->extend(
            (new Extend\Conditional())
                ->when(false, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_instantiate_extender_if_condition_is_true_using_callback()
    {
        $this->extend(
            (new Extend\Conditional())
                ->when(true, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_not_work_if_extension_is_disabled()
    {
        $this->extend(
            (new Extend\Conditional())
                ->whenExtensionEnabled('dummy-extension-id', TestExtender::class)
        );

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_works_when_setting_matches_expected_value()
    {
        $this->setting('test_setting', 'expected_value');

        $this->extend(
            (new Extend\Conditional())
                ->whenSetting('test_setting', 'expected_value', fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_not_work_when_setting_does_not_match_expected_value()
    {
        $this->setting('test_setting', 'different_value');

        $this->extend(
            (new Extend\Conditional())
                ->whenSetting('test_setting', 'expected_value', fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_not_work_when_setting_does_not_exist()
    {
        $this->extend(
            (new Extend\Conditional())
                ->whenSetting('nonexistent_setting', 'expected_value', fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_works_when_setting_matches_with_invokable_class()
    {
        $this->setting('test_setting', 'expected_value');

        $this->extend(
            (new Extend\Conditional())
                ->whenSetting('test_setting', 'expected_value', TestExtender::class)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_works_when_setting_matches_boolean_true()
    {
        $this->setting('test_boolean', '1');

        $this->extend(
            (new Extend\Conditional())
                ->whenSetting('test_boolean', true, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_works_with_strict_comparison_when_types_match()
    {
        $this->setting('test_setting', 'exact_value');

        $this->extend(
            (new Extend\Conditional())
                ->whenSetting('test_setting', 'exact_value', fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ], strict: true)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_does_not_work_with_strict_comparison_when_types_differ()
    {
        $this->setting('test_number', '1');

        $this->extend(
            (new Extend\Conditional())
                ->whenSetting('test_number', 1, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ], strict: true)
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }

    #[Test]
    public function conditional_works_with_loose_comparison_when_types_differ()
    {
        $this->setting('test_number', '1');

        $this->extend(
            (new Extend\Conditional())
                ->whenSetting('test_number', 1, fn (): array => [
                    (new Extend\ApiResource(ForumResource::class))
                        ->fields(fn (): array => [
                            Boolean::make('customConditionalAttribute')
                                ->get(fn (): bool => true)
                        ])
                ])
        );

        $this->app();

        $response = $this->send(
            $this->request('GET', '/api', [
                'authenticatedAs' => 1,
            ])
        );

        $payload = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('customConditionalAttribute', $payload['data']['attributes']);
    }
}

class TestExtender
{
    public function __invoke(): array
    {
        return [
            (new Extend\ApiResource(ForumResource::class))
                ->fields(fn (): array => [
                    Boolean::make('customConditionalAttribute')
                        ->get(fn (): bool => true)
                ])
        ];
    }
}
