<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Tests\integration;

use Carbon\Carbon;
use Defuse\Crypto\Key;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\OAuthProvider\KeyManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class KeyStorageTest extends TestCase
{
    /** @var list<string> */
    protected array $keyDirectories = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-oauth-provider');
    }

    /**
     * @return array<string, mixed>
     */
    protected function adminPayload(): array
    {
        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches);
        $this->assertNotEmpty($matches, 'The admin page carried no JSON payload.');

        return json_decode(html_entity_decode($matches[1]), true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function jwks(): array
    {
        return json_decode((string) $this->send($this->request('GET', '/.well-known/jwks.json'))->getBody(), true);
    }

    #[Test]
    public function signing_and_encryption_keys_never_reach_the_admin_frontend(): void
    {
        // First use generates the keys.
        $this->assertSame(200, $this->send($this->request('GET', '/.well-known/jwks.json'))->getStatusCode());

        $keys = $this->app()->getContainer()->make(KeyManager::class);
        $privateKey = $keys->signingKey()->getKeyContents();
        $encryptionKey = $keys->encryptionKey()->saveToAsciiSafeString();

        $settings = json_encode($this->adminPayload()['settings']);

        $this->assertStringNotContainsString('PRIVATE KEY', $settings, 'The signing key must not be sent to admins');
        $this->assertStringNotContainsString($encryptionKey, $settings, 'The encryption key must not be sent to admins');
        $this->assertNotEmpty($privateKey);
    }

    #[Test]
    public function keys_are_stored_in_the_database_on_first_use(): void
    {
        $directory = $this->keyDirectory();
        $keys = $this->keyManager($directory);

        $privateKey = $keys->signingKey()->getKeyContents();
        $encryptionKey = $keys->encryptionKey()->saveToAsciiSafeString();

        $this->assertSame($privateKey, $this->storedKey(KeyManager::SIGNING));
        $this->assertSame($encryptionKey, $this->storedKey(KeyManager::ENCRYPTION));
        $this->assertDirectoryDoesNotExist($directory, 'Nothing is written to local storage');
    }

    #[Test]
    public function concurrent_first_use_ends_with_one_key_of_each_type(): void
    {
        // A looks for keys and finds none; B stores them; A carries on.
        $b = $this->keyManager();
        $a = $this->keyManager(staleQueries: 1);

        $bPrivate = $b->signingKey()->getKeyContents();
        $bEncryption = $b->encryptionKey()->saveToAsciiSafeString();
        $aPrivate = $a->signingKey()->getKeyContents();
        $aEncryption = $a->encryptionKey()->saveToAsciiSafeString();

        $this->assertSame($bPrivate, $aPrivate, 'Both requests must end up signing with one key');
        $this->assertSame($bEncryption, $aEncryption, 'Both requests must end up with one encryption key');
        $this->assertSame(2, $this->database()->table(KeyManager::TABLE)->count());
    }

    #[Test]
    public function keys_in_local_storage_are_taken_over(): void
    {
        $directory = $this->legacyKeyDirectory($privateKey, $encryptionKey);

        $keys = $this->keyManager($directory);

        $this->assertSame($privateKey, $keys->signingKey()->getKeyContents(), 'Tokens signed before the upgrade stay valid');
        $this->assertSame($encryptionKey, $keys->encryptionKey()->saveToAsciiSafeString(), 'Refresh tokens issued before the upgrade stay valid');
        $this->assertSame($privateKey, $this->storedKey(KeyManager::SIGNING));
        $this->assertFileExists($directory.'/'.KeyManager::PRIVATE_KEY_FILE, 'Servers still on the earlier version keep reading the file');
    }

    #[Test]
    public function both_keys_are_taken_over_together(): void
    {
        $directory = $this->legacyKeyDirectory($privateKey, $encryptionKey);

        $this->keyManager($directory)->signingKey();

        $this->assertSame($privateKey, $this->storedKey(KeyManager::SIGNING));
        $this->assertSame($encryptionKey, $this->storedKey(KeyManager::ENCRYPTION), 'Another server must not take over its own encryption key');
    }

    #[Test]
    public function rotating_before_first_use_keeps_what_the_earlier_keys_issued_valid(): void
    {
        $directory = $this->legacyKeyDirectory($privateKey, $encryptionKey);

        $this->keyManager($directory)->rotate();
        $keys = $this->keyManager($directory);

        $this->assertNotSame($privateKey, $keys->signingKey()->getKeyContents());
        $this->assertSame(KeyManager::idOf(KeyManager::SIGNING, $privateKey), $keys->verificationKeys()[1]['id'] ?? null);
        $this->assertSame($encryptionKey, ($keys->decryptionKeys()[1] ?? null)?->saveToAsciiSafeString());
    }

    #[Test]
    public function a_damaged_key_in_local_storage_is_an_error_and_nothing_is_stored(): void
    {
        $directory = $this->legacyKeyDirectory();
        file_put_contents($directory.'/'.KeyManager::ENCRYPTION_KEY_FILE, 'damaged');

        $error = '';

        try {
            $this->keyManager($directory)->signingKey();
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }

        $this->assertStringContainsString(KeyManager::ENCRYPTION_KEY_FILE.' is not an encryption key', $error);
        $this->assertSame(0, $this->database()->table(KeyManager::TABLE)->count());
    }

    #[Test]
    public function a_key_file_that_cannot_be_read_is_an_error_not_a_new_key(): void
    {
        // As when a command runs as another user than the web server.
        $directory = $this->keyDirectory();
        mkdir($directory, 0700);
        file_put_contents($directory.'/'.KeyManager::PRIVATE_KEY_FILE, KeyManager::generate(KeyManager::SIGNING));
        chmod($directory.'/'.KeyManager::PRIVATE_KEY_FILE, 0000);

        $this->assertKeysNotReplaced($directory, $directory.'/'.KeyManager::PRIVATE_KEY_FILE);
    }

    #[Test]
    public function a_key_directory_that_cannot_be_read_is_an_error_not_new_keys(): void
    {
        $directory = $this->keyDirectory();
        mkdir($directory, 0700);
        file_put_contents($directory.'/'.KeyManager::PRIVATE_KEY_FILE, KeyManager::generate(KeyManager::SIGNING));
        chmod($directory, 0000);

        $this->assertKeysNotReplaced($directory, $directory);
    }

    #[Test]
    public function keys_in_a_storage_directory_that_cannot_be_listed_are_taken_over(): void
    {
        $parent = $this->keyDirectory();
        mkdir($parent, 0700);
        $this->keyDirectories[] = $parent.'/oauth-provider';
        rename($this->legacyKeyDirectory($privateKey), $parent.'/oauth-provider');
        chmod($parent, 0100);

        $this->assertSame($privateKey, $this->keyManager($parent.'/oauth-provider')->signingKey()->getKeyContents());
    }

    #[Test]
    public function a_storage_directory_that_cannot_be_entered_is_an_error_not_new_keys(): void
    {
        $parent = $this->keyDirectory();
        mkdir($directory = $this->keyDirectories[] = $parent.'/oauth-provider', 0700, true);
        file_put_contents($directory.'/'.KeyManager::PRIVATE_KEY_FILE, KeyManager::generate(KeyManager::SIGNING));
        chmod($parent, 0000);

        $this->assertKeysNotReplaced($directory, $parent);
    }

    protected function assertKeysNotReplaced(string $directory, string $unreadable): void
    {
        if (is_dir($unreadable) ? is_executable($unreadable) : is_readable($unreadable)) {
            $this->markTestSkipped('File permissions do not apply to this user, such as root.');
        }

        $error = '';

        try {
            $this->keyManager($directory)->signingKey();
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }

        $this->assertStringContainsString("Run this as the web server's user", $error, 'A key that could not be read must not be replaced');
        $this->assertSame(0, $this->database()->table(KeyManager::TABLE)->count(), 'No key is stored in its place');
    }

    #[Test]
    public function keys_kept_in_settings_are_taken_over(): void
    {
        $privateKey = KeyManager::generate(KeyManager::SIGNING);
        $encryptionKey = KeyManager::generate(KeyManager::ENCRYPTION);

        $settings = $this->app()->getContainer()->make(SettingsRepositoryInterface::class);
        $settings->set(KeyManager::PRIVATE_KEY_SETTING, $privateKey);
        $settings->set(KeyManager::PUBLIC_KEY_SETTING, KeyManager::publicKeyOf($privateKey));
        $settings->set(KeyManager::ENCRYPTION_KEY_SETTING, $encryptionKey);

        $keys = $this->keyManager();

        $this->assertSame($privateKey, $keys->signingKey()->getKeyContents(), 'The existing signing key is kept');
        $this->assertSame($encryptionKey, $keys->encryptionKey()->saveToAsciiSafeString(), 'The existing encryption key is kept');
        $this->assertSame(0, $this->database()->table('settings')->where('key', 'like', 'flarum-oauth-provider.%_key')->count(), 'The keys are gone from the settings');
    }

    #[Test]
    public function a_key_left_in_the_settings_is_removed_once_the_database_holds_the_keys(): void
    {
        $privateKey = $this->keyManager()->signingKey()->getKeyContents();

        // A request stored the key but died before clearing the setting.
        $settings = $this->app()->getContainer()->make(SettingsRepositoryInterface::class);
        $settings->set(KeyManager::PRIVATE_KEY_SETTING, $privateKey);

        $this->keyManager()->signingKey();

        $this->assertSame(0, $this->database()->table('settings')->where('key', KeyManager::PRIVATE_KEY_SETTING)->count(), 'The key must not stay in the settings');
    }

    #[Test]
    public function keys_set_in_config_take_precedence(): void
    {
        $this->config('oauth_provider.signing_key', $privateKey = KeyManager::generate(KeyManager::SIGNING));
        $this->config('oauth_provider.encryption_key', $encryptionKey = KeyManager::generate(KeyManager::ENCRYPTION));

        $keys = $this->keyManager();

        $this->assertSame($privateKey, $keys->signingKey()->getKeyContents());
        $this->assertSame($encryptionKey, $keys->encryptionKey()->saveToAsciiSafeString());
        $this->assertSame([KeyManager::idOf(KeyManager::SIGNING, $privateKey)], array_column($this->jwks()['keys'], 'kid'));
        $this->assertSame(0, $this->database()->table(KeyManager::TABLE)->count(), 'Nothing is stored');
    }

    #[Test]
    public function keys_replaced_in_config_keep_verifying_and_decrypting(): void
    {
        $this->config('oauth_provider', [
            'signing_key' => $privateKey = KeyManager::generate(KeyManager::SIGNING),
            'previous_signing_keys' => [$previousPrivateKey = KeyManager::generate(KeyManager::SIGNING)],
            'encryption_key' => $encryptionKey = KeyManager::generate(KeyManager::ENCRYPTION),
            'previous_encryption_keys' => [$previousEncryptionKey = KeyManager::generate(KeyManager::ENCRYPTION)],
        ]);

        $keys = $this->keyManager();

        $this->assertSame($privateKey, $keys->signingKey()->getKeyContents(), 'The new key signs');
        $this->assertSame(
            [KeyManager::idOf(KeyManager::SIGNING, $privateKey), KeyManager::idOf(KeyManager::SIGNING, $previousPrivateKey)],
            array_column($this->jwks()['keys'], 'kid'),
            'Both keys are published, the new one first'
        );
        $this->assertSame(
            [$encryptionKey, $previousEncryptionKey],
            array_map(fn (Key $key) => $key->saveToAsciiSafeString(), $keys->decryptionKeys()),
        );
    }

    #[Test]
    public function an_empty_key_in_config_is_an_error(): void
    {
        // What config.php gets from getenv() when the variable isn't set.
        $this->config('oauth_provider.signing_key', false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('oauth_provider.signing_key in config.php is empty.');

        $this->keyManager()->signingKey();
    }

    #[Test]
    public function a_null_key_in_config_is_an_error(): void
    {
        $this->config('oauth_provider.encryption_key', null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('oauth_provider.encryption_key in config.php is empty.');

        $this->keyManager()->encryptionKey();
    }

    #[Test]
    public function a_signing_key_shorter_than_2048_bits_in_config_is_an_error(): void
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $key);
        $this->config('oauth_provider.signing_key', $key);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('at least 2048 bits');

        $this->keyManager()->signingKey();
    }

    #[Test]
    public function a_malformed_key_in_config_is_an_error_that_does_not_repeat_it(): void
    {
        $this->config('oauth_provider.encryption_key', 'not-a-key-secret');

        try {
            $this->keyManager()->encryptionKey();
            $this->fail('A malformed key must not be used');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('oauth_provider.encryption_key', $e->getMessage());
            $this->assertStringNotContainsString('not-a-key-secret', $e->getMessage());
        }
    }

    #[Test]
    public function keys_set_in_config_are_not_rotated_here(): void
    {
        $this->config('oauth_provider.signing_key', KeyManager::generate(KeyManager::SIGNING));
        $this->config('oauth_provider.encryption_key', KeyManager::generate(KeyManager::ENCRYPTION));

        $this->expectException(RuntimeException::class);

        $this->keyManager()->rotate();
    }

    #[Test]
    public function a_stored_key_is_rotated_while_the_other_is_set_in_config(): void
    {
        $this->config('oauth_provider.signing_key', KeyManager::generate(KeyManager::SIGNING));

        $this->keyManager()->rotate();

        $this->assertSame(0, $this->database()->table(KeyManager::TABLE)->where('type', KeyManager::SIGNING)->count(), 'The signing key is replaced in config.php');
        $this->assertCount(2, $this->keyManager()->decryptionKeys());
    }

    #[Test]
    public function stored_keys_that_config_overrides_can_be_deleted(): void
    {
        $this->config('oauth_provider.signing_key', KeyManager::generate(KeyManager::SIGNING));

        // Stored before the signing key moved to config.php.
        foreach ([KeyManager::SIGNING, KeyManager::ENCRYPTION] as $type) {
            $key = KeyManager::generate($type);
            $this->database()->table(KeyManager::TABLE)->insert(['id' => KeyManager::idOf($type, $key), 'type' => $type, 'key' => $key, 'in_use' => true, 'created_at' => Carbon::now()]);
        }

        $this->assertSame([KeyManager::SIGNING], $this->keyManager()->deleteStoredKeys());
        $this->assertSame([KeyManager::ENCRYPTION], $this->database()->table(KeyManager::TABLE)->pluck('type')->all());
    }

    #[Test]
    public function a_key_that_could_not_be_stored_is_not_in_the_error(): void
    {
        $privateKey = KeyManager::generate(KeyManager::SIGNING);
        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->set(KeyManager::PRIVATE_KEY_SETTING, $privateKey);

        $error = null;

        try {
            $this->keyManager(failingInsert: true)->signingKey();
        } catch (RuntimeException $e) {
            $error = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertStringContainsString('Could not store the OAuth keys', $error->getMessage());
        $this->assertStringNotContainsString(explode("\n", $privateKey)[1], $error->getMessage());
        $this->assertNull($error->getPrevious(), 'The database error carries the key');
    }

    #[Test]
    public function a_key_id_that_looks_like_a_number_is_published_as_a_string(): void
    {
        $key = KeyManager::generate(KeyManager::SIGNING);
        $container = $this->app()->getContainer();
        $container->instance(KeyManager::class, new class($key, $container->make(Paths::class), $container->make(SettingsRepositoryInterface::class), $container->make(Config::class), $container->make(ConnectionInterface::class)) extends KeyManager {
            public function __construct(protected string $key, Paths $paths, SettingsRepositoryInterface $settings, Config $config, ConnectionInterface $db)
            {
                parent::__construct($paths, $settings, $config, $db);
            }

            protected function keys(string $type): array
            {
                return [['id' => '1234567890123456', 'key' => $this->key]];
            }
        });

        $this->assertSame(['1234567890123456'], array_column($this->jwks()['keys'], 'kid'));
    }

    protected function storedKey(string $type): ?string
    {
        return $this->database()->table(KeyManager::TABLE)->where('type', $type)->where('in_use', true)->value('key');
    }

    protected function keyDirectory(): string
    {
        return $this->keyDirectories[] = sys_get_temp_dir().'/oauth-provider-keys-'.bin2hex(random_bytes(6));
    }

    protected function legacyKeyDirectory(?string &$privateKey = null, ?string &$encryptionKey = null): string
    {
        mkdir($directory = $this->keyDirectory(), 0700);
        file_put_contents($directory.'/'.KeyManager::PRIVATE_KEY_FILE, $privateKey = KeyManager::generate(KeyManager::SIGNING));
        file_put_contents($directory.'/'.KeyManager::ENCRYPTION_KEY_FILE, $encryptionKey = KeyManager::generate(KeyManager::ENCRYPTION));

        return $directory;
    }

    /**
     * @param int $staleQueries How many lookups find no keys, as when another
     *                          server stores them meanwhile.
     */
    protected function keyManager(?string $directory = null, int $staleQueries = 0, bool $failingInsert = false): KeyManager
    {
        $container = $this->app()->getContainer();

        return new class($container->make(Paths::class), $container->make(SettingsRepositoryInterface::class), $container->make(Config::class), $container->make(ConnectionInterface::class), $directory ?? $this->keyDirectory(), $staleQueries, $failingInsert) extends KeyManager {
            protected int $queries = 0;

            public function __construct(Paths $paths, SettingsRepositoryInterface $settings, Config $config, ConnectionInterface $db, protected string $keyDirectory, protected int $staleQueries, protected bool $failingInsert)
            {
                parent::__construct($paths, $settings, $config, $db);
            }

            protected function directory(): string
            {
                return $this->keyDirectory;
            }

            protected function query(): array
            {
                return ++$this->queries <= $this->staleQueries ? [KeyManager::SIGNING => [], KeyManager::ENCRYPTION => []] : parent::query();
            }

            protected function row(string $type, string $key, \Carbon\Carbon $now): array
            {
                return parent::row($type, $key, $now) + ($this->failingInsert ? ['no_such_column' => true] : []);
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->keyDirectories as $directory) {
            @chmod($directory, 0700);
        }

        // Nested directories were added after their parent.
        foreach (array_reverse($this->keyDirectories) as $directory) {
            array_map(fn (string $file): bool => is_file($file) && chmod($file, 0600) && unlink($file), glob($directory.'/{,.}*[!.]*', GLOB_BRACE) ?: []);
            @rmdir($directory);
        }

        parent::tearDown();
    }
}
