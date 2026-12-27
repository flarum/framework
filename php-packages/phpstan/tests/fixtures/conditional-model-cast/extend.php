<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Extend;
use Flarum\User\User;

return [
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-tags', fn (): array => [
            (new Extend\Model(User::class))
                ->cast('enabled_extension_cast', 'boolean'),
        ])
        ->whenExtensionDisabled('flarum-tags', function () {
            return [
                (new Extend\Model(User::class))
                    ->cast('disabled_extension_cast', 'boolean'),
            ];
        })
        ->whenSetting('theme', 'dark', fn (): array => [
            (new Extend\Model(User::class))
                ->cast('setting_cast', 'boolean'),
        ])
        ->when(true, fn (): array => [
            (new Extend\Model(User::class))
                ->cast('generic_condition_cast', 'boolean'),
        ]),
];
