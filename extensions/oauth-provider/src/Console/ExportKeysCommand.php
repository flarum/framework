<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Console;

use Defuse\Crypto\Key;
use Flarum\OAuthProvider\KeyManager;
use Illuminate\Console\Command;

/**
 * For moving the keys a forum already uses to config.php or a secrets
 * manager without invalidating any token.
 */
class ExportKeysCommand extends Command
{
    use PrintsKeysForConfig;

    protected $signature = 'oauth:keys:export';

    protected $description = 'Prints the OAuth keys in use, and those they replaced that still verify or decrypt, for config.php.';

    public function handle(KeyManager $keys): void
    {
        $this->printForConfig([
            'signing_key' => $keys->signingKey()->getKeyContents(),
            'encryption_key' => $keys->encryptionKey()->saveToAsciiSafeString(),
            'previous_signing_keys' => array_column(array_slice($keys->verificationKeys(), 1), 'publicKey'),
            'previous_encryption_keys' => array_map(fn (Key $key) => $key->saveToAsciiSafeString(), array_slice($keys->decryptionKeys(), 1)),
        ]);
    }
}
