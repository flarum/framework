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

class RotateKeysCommand extends Command
{
    protected $signature = 'oauth:keys:rotate
        {--revoke-replaced : Also invalidate every token and code the replaced keys issued, for keys that may have leaked}';

    protected $description = 'Replaces the OAuth signing and encryption keys stored in the database.';

    public function handle(KeyManager $keys): int
    {
        $configured = array_values(array_filter([KeyManager::SIGNING, KeyManager::ENCRYPTION], $keys->configured(...)));

        if (count($configured) === 2) {
            $this->error('The keys are set in config.php: replace them there, and keep the replaced ones in previous_signing_keys for two hours and in previous_encryption_keys for 32 days.');

            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke-replaced');

        $keys->rotate($revoke);

        $this->info($revoke
            ? 'Replaced the stored keys. Every token and code the replaced keys issued is now invalid here: connected applications must ask members to sign in again, and those that check tokens themselves stop accepting them once they fetch /.well-known/jwks.json again.'
            : 'Replaced the stored keys. Tokens and codes the replaced keys issued stay valid until they expire.');

        foreach ($configured as $type) {
            $this->warn("The $type key is set in config.php: replace it there.");
        }

        return self::SUCCESS;
    }
}
