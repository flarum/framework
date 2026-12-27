<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

return [
    // Any scheme but "auto" used to apply to everyone, whatever this setting
    // said, and it was only kept in step when saved from the Appearance page.
    'up' => function (Builder $schema): void {
        $settings = $schema->getConnection()->table('settings');

        $scheme = (clone $settings)->where('key', 'color_scheme')->value('value');

        if ($scheme && $scheme !== 'auto') {
            $settings->updateOrInsert(['key' => 'allow_user_color_scheme'], ['value' => '0']);
        }
    },

    'down' => function (Builder $schema): void {
        // The setting had no effect before.
    }
];
