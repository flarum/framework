<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace DeclareBeforeNamespaceFixture;

use Flarum\User\User;

function checkDeclaredNamespaceCast(User $user): bool
{
    $user->declared_namespace_cast = true;

    return $user->declared_namespace_cast;
}
