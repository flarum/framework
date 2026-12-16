<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Tests\integration\console;

use Carbon\Carbon;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\OAuthProvider\KeyManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\ConsoleTestCase;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;

class KeysCommandTest extends ConsoleTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-oauth-provider');
    }

    protected function keys(): KeyManager
    {
        return $this->app()->getContainer()->make(KeyManager::class);
    }

    /**
     * @return array<string, string|list<string>>
     */
    protected function printedConfig(string $output): array
    {
        $snippet = substr($output, (int) strpos($output, "'oauth_provider' => ["));

        // Evaluated as config.php would: proves the snippet is valid PHP.
        $config = eval('return ['.$snippet.'];');

        return $config['oauth_provider'];
    }

    /**
     * @param array<string, string|list<string>> $config
     */
    protected function configuredKeys(array $config): KeyManager
    {
        // The forum is already booted with its own config.php: try them in another.
        $container = $this->app()->getContainer();

        return new KeyManager(
            $container->make(Paths::class),
            $container->make(SettingsRepositoryInterface::class),
            new Config(['url' => 'http://localhost', 'oauth_provider' => $config]),
            $container->make(ConnectionInterface::class),
        );
    }

    #[Test]
    public function generated_keys_work_in_config_php(): void
    {
        $config = $this->printedConfig($this->runCommand(['command' => 'oauth:keys:generate']));

        $this->assertSame(['signing_key', 'encryption_key'], array_keys($config));
        $this->assertSame(0, $this->database()->table(KeyManager::TABLE)->count(), 'Nothing is stored');

        $keys = $this->configuredKeys($config);

        $this->assertSame($config['signing_key'], $keys->signingKey()->getKeyContents());
        $this->assertSame($config['encryption_key'], $keys->encryptionKey()->saveToAsciiSafeString());
    }

    #[Test]
    public function exported_keys_are_the_ones_in_use_and_those_still_verifying(): void
    {
        $replaced = $this->keys()->signingKey();
        $this->keys()->encryptionKey();
        $this->keys()->rotate();
        $keys = $this->keys();

        $config = $this->printedConfig($this->runCommand(['command' => 'oauth:keys:export']));

        $this->assertSame($keys->signingKey()->getKeyContents(), $config['signing_key']);
        $this->assertSame($keys->encryptionKey()->saveToAsciiSafeString(), $config['encryption_key']);
        $this->assertSame([KeyManager::publicKeyOf($replaced->getKeyContents())], $config['previous_signing_keys']);
        $this->assertCount(1, $config['previous_encryption_keys']);

        $configured = $this->configuredKeys($config);
        $this->assertSame(array_column($keys->verificationKeys(), 'id'), array_column($configured->verificationKeys(), 'id'), 'The replaced key verifies from config.php');
        $this->assertCount(2, $configured->decryptionKeys());
    }

    #[Test]
    public function rotating_replaces_the_key_in_use(): void
    {
        $before = $this->keys()->signingKey()->id;

        $this->runCommand(['command' => 'oauth:keys:rotate']);

        $this->assertSame([$this->keys()->signingKey()->id, $before], array_column($this->keys()->verificationKeys(), 'id'));
    }

    #[Test]
    public function keys_set_in_config_php_are_not_rotated(): void
    {
        $this->config('oauth_provider.signing_key', $key = KeyManager::generate(KeyManager::SIGNING));
        $this->config('oauth_provider.encryption_key', KeyManager::generate(KeyManager::ENCRYPTION));

        $this->runCommand(['command' => 'oauth:keys:rotate']);

        $this->assertSame($key, $this->keys()->signingKey()->getKeyContents());
        $this->assertSame(0, $this->database()->table(KeyManager::TABLE)->count(), 'Nothing is generated');
    }

    #[Test]
    public function the_status_names_the_source_and_never_a_secret(): void
    {
        $id = $this->keys()->signingKey()->id;

        $output = $this->runCommand(['command' => 'oauth:keys']);

        $this->assertStringContainsString('from the database', $output);
        $this->assertStringContainsString("$id (in use)", $output);
        $this->assertStringNotContainsString('PRIVATE KEY', $output);
        $this->assertStringNotContainsString($this->keys()->encryptionKey()->saveToAsciiSafeString(), $output);
    }

    #[Test]
    public function stored_keys_are_deleted_once_config_php_holds_them(): void
    {
        $this->config('oauth_provider.signing_key', KeyManager::generate(KeyManager::SIGNING));
        $this->config('oauth_provider.encryption_key', KeyManager::generate(KeyManager::ENCRYPTION));

        // Stored before the keys moved to config.php.
        foreach ([KeyManager::SIGNING, KeyManager::ENCRYPTION] as $type) {
            $key = KeyManager::generate($type);
            $this->database()->table(KeyManager::TABLE)->insert(['id' => KeyManager::idOf($type, $key), 'type' => $type, 'key' => $key, 'in_use' => true, 'created_at' => Carbon::now()]);
        }

        $this->assertStringContainsString('oauth:keys:delete-stored', $this->runCommand(['command' => 'oauth:keys']));

        $this->runCommand(['command' => 'oauth:keys:delete-stored']);

        $this->assertSame(0, $this->database()->table(KeyManager::TABLE)->count());
    }

    #[Test]
    public function stored_keys_in_use_are_not_deleted(): void
    {
        $this->keys()->signingKey();

        $this->runCommand(['command' => 'oauth:keys:delete-stored']);

        $this->assertSame(2, $this->database()->table(KeyManager::TABLE)->count());
    }

    #[Test]
    public function the_status_creates_no_keys(): void
    {
        $output = $this->runCommand(['command' => 'oauth:keys']);

        $this->assertStringContainsString('none yet', $output);
        $this->assertSame(0, $this->database()->table(KeyManager::TABLE)->count());
    }
}
