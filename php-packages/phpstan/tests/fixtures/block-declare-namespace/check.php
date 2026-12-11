<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace BlockDeclareNamespaceFixture;

use Flarum\User\User;

function checkBlockDeclaredNamespaceCast(User $user): bool
{
    $user->block_declared_namespace_cast = true;

    return $user->block_declared_namespace_cast;
}

function checkUnreachableAfterReturnCast(User $user): mixed
{
    return $user->unreachable_after_return_cast;
}
