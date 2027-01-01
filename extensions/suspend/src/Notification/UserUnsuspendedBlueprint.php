<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Suspend\Notification;

use Carbon\CarbonInterface;
use Flarum\Database\AbstractModel;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\User\User;
use Illuminate\Support\Carbon;

class UserUnsuspendedBlueprint implements BlueprintInterface, AlertableInterface, MailableInterface
{
    /**
     * Null in jobs queued before Flarum 2.1.3.
     */
    protected ?CarbonInterface $unsuspendedAt = null;

    public function __construct(
        public User $user
    ) {
        // Notifications are matched by their data, so it can't change between calls.
        $this->unsuspendedAt = Carbon::now();
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->user;
    }

    public function getFromUser(): ?User
    {
        return null;
    }

    public function getData(): ?CarbonInterface
    {
        return $this->unsuspendedAt;
    }

    public static function getType(): string
    {
        return 'userUnsuspended';
    }

    public static function getSubjectModel(): string
    {
        return User::class;
    }

    public function getEmailViews(): array
    {
        return [
            'text' => 'flarum-suspend::emails.plain.unsuspended',
            'html' => 'flarum-suspend::emails.html.unsuspended', ];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return $translator->trans('flarum-suspend.email.unsuspended.subject');
    }
}
