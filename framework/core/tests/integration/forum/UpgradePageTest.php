<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Foundation\Application;
use Flarum\Foundation\HighMaintenanceModeHandler;
use Flarum\Foundation\MaintenanceMode;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class UpgradePageTest extends TestCase
{
    #[Test]
    public function upgrade_page_returns_503_when_version_is_outdated(): void
    {
        $this->setting('version', '0.1.0');

        $response = $this->send(
            $this->request('GET', '/')
        );

        $this->assertEquals(503, $response->getStatusCode());
        $this->assertStringContainsString('Update Flarum', (string) $response->getBody());
    }

    #[Test]
    public function upgrade_page_is_not_shown_when_version_matches(): void
    {
        $this->setting('version', Application::VERSION);

        $response = $this->send(
            $this->request('GET', '/')
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringNotContainsString('Update Flarum', (string) $response->getBody());
    }

    public static function maintenanceModes(): array
    {
        return [
            'low' => [MaintenanceMode::LOW],
            'safe' => [MaintenanceMode::SAFE],
        ];
    }

    #[Test]
    #[DataProvider('maintenanceModes')]
    public function maintenance_page_replaces_upgrade_page_when_mode_set_in_settings(string $mode): void
    {
        $this->setting('version', '0.1.0');
        $this->setting('maintenance_mode', $mode);

        $response = $this->send(
            $this->request('GET', '/')->withHeader('Accept', 'text/html')
        );

        $this->assertEquals(503, $response->getStatusCode());
        $this->assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString(HighMaintenanceModeHandler::MESSAGE, (string) $response->getBody());
        $this->assertStringNotContainsString('Update Flarum', (string) $response->getBody());
    }

    #[Test]
    public function maintenance_page_replaces_upgrade_page_when_mode_set_in_config(): void
    {
        $this->setting('version', '0.1.0');
        $this->config('offline', MaintenanceMode::LOW);

        $response = $this->send(
            $this->request('GET', '/')->withHeader('Accept', 'text/html')
        );

        $this->assertEquals(503, $response->getStatusCode());
        $this->assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString(HighMaintenanceModeHandler::MESSAGE, (string) $response->getBody());
        $this->assertStringNotContainsString('Update Flarum', (string) $response->getBody());
    }

    #[Test]
    public function api_gets_maintenance_error_instead_of_upgrade_page_in_maintenance_mode(): void
    {
        $this->setting('version', '0.1.0');
        $this->setting('maintenance_mode', MaintenanceMode::LOW);

        $response = $this->send(
            $this->request('GET', '/api/discussions')->withHeader('Accept', 'application/vnd.api+json')
        );

        $this->assertEquals(503, $response->getStatusCode());
        $this->assertStringStartsWith('application/vnd.api+json', $response->getHeaderLine('Content-Type'));
        $this->assertEquals(
            ['errors' => [['status' => '503', 'title' => HighMaintenanceModeHandler::MESSAGE]]],
            json_decode((string) $response->getBody(), true)
        );
    }

    #[Test]
    public function upgrade_page_stays_reachable_at_update_address_in_maintenance_mode(): void
    {
        $this->setting('version', '0.1.0');
        $this->setting('maintenance_mode', MaintenanceMode::LOW);

        $response = $this->send(
            $this->request('GET', '/')->withHeader('Accept', 'text/html')->withQueryParams(['update' => ''])
        );

        $this->assertEquals(503, $response->getStatusCode());
        $this->assertStringContainsString('Update Flarum', (string) $response->getBody());
    }

    #[Test]
    public function updater_still_takes_posts_in_maintenance_mode(): void
    {
        $this->setting('version', '0.1.0');
        $this->setting('maintenance_mode', MaintenanceMode::LOW);

        $response = $this->send(
            $this->request('POST', '/')->withParsedBody([
                'databaseUsername' => 'wrong',
                'databasePassword' => 'wrong',
            ])
        );

        $this->assertEquals(500, $response->getStatusCode());
        $this->assertEquals('Incorrect database credentials.', (string) $response->getBody());
    }

    #[Test]
    public function high_maintenance_mode_hides_update_address_too(): void
    {
        $this->setting('version', '0.1.0');
        $this->config('offline', MaintenanceMode::HIGH);

        $response = $this->send(
            $this->request('GET', '/')->withHeader('Accept', 'text/html')->withQueryParams(['update' => ''])
        );

        $this->assertEquals(503, $response->getStatusCode());
        $this->assertStringContainsString(HighMaintenanceModeHandler::MESSAGE, (string) $response->getBody());
        $this->assertStringNotContainsString('Update Flarum', (string) $response->getBody());
    }
}
