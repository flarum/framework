<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Console;

use Flarum\Foundation\Paths;
use Flarum\OAuthProvider\KeyManager;
use Illuminate\Console\Command;

class KeysCommand extends Command
{
    protected $signature = 'oauth:keys';

    protected $description = 'Shows where the OAuth signing and encryption keys come from, and which are in use.';

    public function handle(KeyManager $keys, Paths $paths): void
    {
        $source = fn (string $type): string => $keys->configured($type) ? 'config.php' : 'the database';

        if ($keys->created(KeyManager::SIGNING)) {
            $this->line('Signing keys, from '.$source(KeyManager::SIGNING).', published in /.well-known/jwks.json:');

            foreach ($keys->verificationKeys() as $index => $key) {
                $this->line("  {$key['id']} ".($index === 0 ? '(in use)' : '(replaced, verifies what it signed until that expires)'));
            }
        } else {
            $this->line('Signing keys: none yet.');
        }

        if ($keys->created(KeyManager::ENCRYPTION)) {
            $this->line('Encryption keys, from '.$source(KeyManager::ENCRYPTION).': 1 in use, '.(count($keys->decryptionKeys()) - 1).' replaced.');
        } else {
            $this->line('Encryption keys: none yet.');
        }

        foreach ([KeyManager::SIGNING, KeyManager::ENCRYPTION] as $type) {
            if ($keys->configured($type) && $keys->hasStoredKeys($type)) {
                $this->newLine();
                $this->warn("The database still holds $type keys, which config.php overrides: once every server has them in config.php, delete them with oauth:keys:delete-stored.");
            }
        }

        if (is_dir($paths->storage.'/oauth-provider')) {
            $this->newLine();
            $this->warn($keys->created(KeyManager::SIGNING) && $keys->created(KeyManager::ENCRYPTION)
                ? 'storage/oauth-provider/ holds keys from an earlier version, taken over by now: delete it once every server runs this version.'
                : 'storage/oauth-provider/ holds keys from an earlier version: they are taken over on first use.');
        }
    }
}
