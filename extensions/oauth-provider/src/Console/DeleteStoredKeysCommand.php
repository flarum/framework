<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Console;

use Flarum\OAuthProvider\KeyManager;
use Illuminate\Console\Command;

class DeleteStoredKeysCommand extends Command
{
    protected $signature = 'oauth:keys:delete-stored';

    protected $description = 'Deletes the OAuth keys stored in the database that config.php overrides, once every server has them in config.php.';

    public function handle(KeyManager $keys): int
    {
        $deleted = $keys->deleteStoredKeys();

        if ($deleted === []) {
            $this->error('No keys are set in config.php: the stored keys are the ones in use.');

            return self::FAILURE;
        }

        $this->info('Deleted the stored '.implode(' and ', $deleted).' keys. Database backups made before still hold them.');

        return self::SUCCESS;
    }
}
