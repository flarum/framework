<?php

declare(strict_types=1);

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace DeclareBeforeNamespaceFixture;

use Flarum\Extend;
use Flarum\User\User;

$settings = new Extend\Settings();

return [
    $settings->default('declare_before_namespace.setting', 'value'),
    $settings->default(...),
    (new Extend\Model(User::class))
        ->cast('declared_namespace_cast', 'boolean'),
];
