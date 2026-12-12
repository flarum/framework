<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Access;

use Flarum\Messages\DialogMessageFlag;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

class ScopeDialogMessageFlagVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        if (! $actor->hasPermission(DialogMessageFlag::VIEW_PERMISSION)) {
            $query->whereRaw('1 = 0');
        }
    }
}
