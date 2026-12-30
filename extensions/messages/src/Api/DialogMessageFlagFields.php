<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageFlag;
use Flarum\Messages\MessageFlagCounts;
use Flarum\User\User;

class DialogMessageFlagFields
{
    public static function message(): array
    {
        return [
            Schema\Boolean::make('canFlag')
                ->get(fn (DialogMessage $message, Context $context): bool => $context->getActor()->can('flag', $message)),
        ];
    }

    public static function forum(): array
    {
        return [
            Schema\Boolean::make('canViewMessageFlags')
                ->get(fn (object $model, Context $context): bool => $context->getActor()->hasPermission(DialogMessageFlag::VIEW_PERMISSION)),
            Schema\Integer::make('messageFlagCount')
                ->visible(fn (object $model, Context $context): bool => $context->getActor()->hasPermission(DialogMessageFlag::VIEW_PERMISSION))
                ->get(fn (object $model, Context $context): int => MessageFlagCounts::total($context->getActor())),
        ];
    }

    public static function user(): array
    {
        return [
            Schema\Integer::make('newMessageFlagCount')
                ->visible(fn (User $user, Context $context): bool => $context->getActor()->id === $user->id && $user->hasPermission(DialogMessageFlag::VIEW_PERMISSION))
                ->get(fn (User $user): int => MessageFlagCounts::new($user)),
        ];
    }
}
