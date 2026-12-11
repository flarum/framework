<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace DeclareBeforeNamespaceFixture;

use Flarum\Extend;
use Flarum\User\User;

return [
    (new Extend\Model(User::class))
        ->cast('declared_namespace_cast', 'boolean'),
];
