<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Mail;

use Flarum\Mail\SendmailDriver;
use Flarum\Testing\unit\TestCase;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Transport\SendmailTransport;

class SendmailDriverTest extends TestCase
{
    private SendmailDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driver = new SendmailDriver();
    }

    #[Test]
    public function has_no_available_settings(): void
    {
        $this->assertEmpty($this->driver->availableSettings());
    }

    #[Test]
    public function can_send(): void
    {
        $this->assertTrue($this->driver->canSend());
    }

    #[Test]
    public function validate_returns_empty_message_bag(): void
    {
        $settings = m::mock(\Flarum\Settings\SettingsRepositoryInterface::class);
        $validator = m::mock(\Illuminate\Contracts\Validation\Factory::class);

        $errors = $this->driver->validate($settings, $validator);

        $this->assertEmpty($errors->all());
    }

    #[Test]
    public function build_transport_returns_sendmail_transport(): void
    {
        $settings = m::mock(\Flarum\Settings\SettingsRepositoryInterface::class);

        $transport = $this->driver->buildTransport($settings);

        $this->assertInstanceOf(SendmailTransport::class, $transport);
    }

    #[Test]
    #[DataProvider('sendmailPaths')]
    public function uses_the_command_php_is_configured_with(string|false $sendmailPath, string $expected): void
    {
        // sendmail_path can't be changed at runtime.
        $driver = m::mock(SendmailDriver::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $driver->shouldReceive('sendmailPath')->andReturn($sendmailPath);

        $transport = $driver->buildTransport(m::mock(\Flarum\Settings\SettingsRepositoryInterface::class));

        $this->assertSame($expected, (new \ReflectionProperty(SendmailTransport::class, 'command'))->getValue($transport));
    }

    public static function sendmailPaths(): array
    {
        $default = '/usr/sbin/sendmail -bs';

        return [
            'read recipients mode' => ['/usr/sbin/sendmail -t -i', '/usr/sbin/sendmail -t -i'],
            'mode as the last flag' => ['/opt/bin/msmtp -i -t', '/opt/bin/msmtp -i -t'],
            'SMTP mode' => ['/opt/bin/sendmail -bs -i', '/opt/bin/sendmail -bs -i'],
            'not available' => [false, $default],
            'empty' => ['', $default],
            'no mode' => ['/usr/local/bin/catchmail', $default],
            'mode combined with another flag' => ['/usr/sbin/sendmail -ti', $default],
        ];
    }
}
