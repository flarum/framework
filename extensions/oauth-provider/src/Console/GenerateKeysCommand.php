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

class GenerateKeysCommand extends Command
{
    use PrintsKeysForConfig;

    protected $signature = 'oauth:keys:generate';

    protected $description = 'Prints new OAuth signing and encryption keys for config.php, without using or storing them.';

    public function handle(): void
    {
        $this->printForConfig([
            'signing_key' => KeyManager::generate(KeyManager::SIGNING),
            'encryption_key' => KeyManager::generate(KeyManager::ENCRYPTION),
        ]);
    }
}
