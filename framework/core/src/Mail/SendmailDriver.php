<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mail;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\MessageBag;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\SendmailTransportFactory;
use Symfony\Component\Mailer\Transport\TransportInterface;

class SendmailDriver implements DriverInterface
{
    public function availableSettings(): array
    {
        return [];
    }

    public function validate(SettingsRepositoryInterface $settings, Factory $validator): MessageBag
    {
        return new MessageBag;
    }

    public function canSend(): bool
    {
        return true;
    }

    public function buildTransport(SettingsRepositoryInterface $settings): TransportInterface
    {
        $command = $this->sendmailPath();

        // Symfony needs -t or -bs as a flag of its own: it throws when there is
        // neither, and mangles a combined one such as -ti.
        $options = preg_match('/ -(t|bs)( |$)/', (string) $command) ? ['command' => $command] : [];

        return (new SendmailTransportFactory())->create(new Dsn('sendmail', 'default', options: $options));
    }

    /**
     * The command PHP's own mail() uses, which hosts set up to suit their mail server.
     */
    protected function sendmailPath(): string|false
    {
        return ini_get('sendmail_path');
    }
}
