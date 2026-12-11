<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace BlockDeclareNamespaceFixture\First {
}

namespace BlockDeclareNamespaceFixture\Second {
    use Flarum\Extend;
    use Flarum\User\User;

    declare(ticks=1) {
        return [
            (new Extend\Model(User::class))
                ->cast('block_declared_namespace_cast', 'boolean'),
        ];
    }
}

namespace BlockDeclareNamespaceFixture\Third {
    use Flarum\Extend;
    use Flarum\User\User;

    declare(ticks=1) {
        return [
            (new Extend\Model(User::class))
                ->cast('unreachable_after_return_cast', 'boolean'),
        ];
    }
}
