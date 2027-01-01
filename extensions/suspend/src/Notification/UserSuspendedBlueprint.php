<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Suspend\Notification;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\User\User;

class UserSuspendedBlueprint implements BlueprintInterface, AlertableInterface, MailableInterface
{
    /**
     * Empty in jobs queued before Flarum 2.1.3.
     *
     * @var array{suspendedUntil?: ?string, suspendedAt?: string}
     */
    protected array $data = [];

    public function __construct(
        public User $user
    ) {
        // Notifications are matched by their data: the time makes each change to a
        // suspension notify again, even when the end date stays the same.
        $this->data = [
            'suspendedUntil' => $user->suspended_until?->toJSON(),
            'suspendedAt' => Carbon::now()->toJSON(),
        ];
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->user;
    }

    public function getFromUser(): ?User
    {
        return null;
    }

    public function getData(): array
    {
        return $this->data;
    }

    public static function getType(): string
    {
        return 'userSuspended';
    }

    public static function getSubjectModel(): string
    {
        return User::class;
    }

    public function getEmailViews(): array
    {
        return [
            'text' => 'flarum-suspend::emails.plain.suspended',
            'html' => 'flarum-suspend::emails.html.suspended', ];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return $translator->trans('flarum-suspend.email.suspended.subject');
    }
}
