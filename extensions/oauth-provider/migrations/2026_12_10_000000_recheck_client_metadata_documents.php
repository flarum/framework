<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

// Documents cached before cross-origin redirects were refused are fetched again.
return [
    'up' => function (Builder $schema): void {
        $schema->getConnection()->table('oauth_provider_clients')
            ->where('source', 'metadata_document')
            ->update(['metadata_expires_at' => null]);
    },
    'down' => function (Builder $schema): void {
    },
];
