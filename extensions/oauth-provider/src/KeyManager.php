<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider;

use Carbon\Carbon;
use DateInterval;
use Defuse\Crypto\Exception\BadFormatException;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Defuse\Crypto\Key;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\OAuthProvider\Server\SigningKey;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * The RSA keys that sign access tokens and ID tokens, and the keys that
 * encrypt authorization codes and refresh tokens.
 *
 * Keys set in config.php under `oauth_provider` take precedence. Otherwise
 * they are generated on first use and kept in their own table, which every
 * server behind the forum shares. They are never settings: every setting is
 * sent to admins' browsers. Keys from earlier versions, in
 * storage/oauth-provider or in the settings, are taken over on first use.
 *
 * A replaced key keeps verifying and decrypting what it issued until that has
 * expired, so rotating the keys invalidates nothing unless asked to.
 */
class KeyManager
{
    public const string TABLE = 'oauth_provider_keys';

    public const string SIGNING = 'signing';
    public const string ENCRYPTION = 'encryption';

    /**
     * How long a replaced key stays usable: longer than anything it issued
     * lives (see AuthorizationServerFactory). Signing keys sign access and ID
     * tokens, which last an hour; encryption keys encrypt refresh tokens,
     * which last a month, up to 31 days.
     */
    public const array RETIRED_KEY_LIFETIME = [
        self::SIGNING => 'PT2H',
        self::ENCRYPTION => 'P32D',
    ];

    /**
     * The config.php entries for each type of key: the one in use, and those
     * it replaced, kept until what they issued has expired. A replaced
     * signing key may be given as its public key.
     */
    public const array CONFIG = [
        self::SIGNING => ['signing_key', 'previous_signing_keys'],
        self::ENCRYPTION => ['encryption_key', 'previous_encryption_keys'],
    ];

    /** Legacy key files in storage/oauth-provider, taken over on first use. */
    public const string PRIVATE_KEY_FILE = 'private.key';
    public const string ENCRYPTION_KEY_FILE = 'encryption.key';

    /** Legacy settings, taken over on first use and then removed. */
    public const string PRIVATE_KEY_SETTING = 'flarum-oauth-provider.private_key';
    public const string PUBLIC_KEY_SETTING = 'flarum-oauth-provider.public_key';
    public const string ENCRYPTION_KEY_SETTING = 'flarum-oauth-provider.encryption_key';

    /** @var array<string, non-empty-list<array{id: string, key: string}>> */
    protected array $loaded = [];

    /** @var array<string, list<array{id: string, key: string, in_use: bool}>>|null */
    protected ?array $stored = null;

    /** @var array<string, string> */
    protected array $publicKeys = [];

    public function __construct(
        protected Paths $paths,
        protected SettingsRepositoryInterface $settings,
        protected Config $config,
        protected ConnectionInterface $db,
    ) {
    }

    public function signingKey(): SigningKey
    {
        $key = $this->keys(self::SIGNING)[0];

        return new SigningKey($key['key'], $key['id']);
    }

    /**
     * @return non-empty-list<array{id: string, publicKey: string}> The one in use first.
     */
    public function verificationKeys(): array
    {
        return array_map(fn (array $key): array => [
            'id' => $key['id'],
            'publicKey' => $this->publicKeys[$key['id']] ??= self::publicKeyOf($key['key']),
        ], $this->keys(self::SIGNING));
    }

    /**
     * The public key of the signing key with the given ID, while it verifies.
     */
    public function verificationKey(string $id): ?string
    {
        foreach ($this->verificationKeys() as $key) {
            if ($key['id'] === $id) {
                return $key['publicKey'];
            }
        }

        return null;
    }

    public function encryptionKey(): Key
    {
        return $this->decryptionKeys()[0];
    }

    /**
     * @return non-empty-list<Key> The one in use first.
     */
    public function decryptionKeys(): array
    {
        return array_map(fn (array $key) => Key::loadFromAsciiSafeString($key['key']), $this->keys(self::ENCRYPTION));
    }

    public function configured(string $type): bool
    {
        return $this->configuredKeys($type) !== null;
    }

    /**
     * Whether there are keys of the given type yet. Unlike the methods that
     * return keys, this never creates them.
     */
    public function created(string $type): bool
    {
        return $this->configured($type) || self::inUse($this->query(), $type);
    }

    /**
     * Reads the keys again on next use, for instances that outlive a request.
     */
    public function forget(): void
    {
        $this->loaded = [];
        $this->stored = null;
    }

    /**
     * Replaces the stored keys; keys set in config.php are replaced there.
     * The replaced ones keep verifying and decrypting until what they issued
     * has expired, unless revoked.
     */
    public function rotate(bool $revokeReplaced = false): void
    {
        $types = array_values(array_filter(array_keys(self::CONFIG), fn (string $type): bool => ! $this->configured($type)));

        if ($types === []) {
            throw new RuntimeException('Keys set in config.php are replaced there.');
        }

        // Keys still in storage/oauth-provider or the settings are replaced
        // too, rather than dropped with everything they issued.
        $this->store($this->query());

        $this->write(fn () => $this->db->transaction(function () use ($types, $revokeReplaced): void {
            $now = Carbon::now();

            foreach ($types as $type) {
                $current = $this->db->table(self::TABLE)->where('type', $type)->where('in_use', true)->lockForUpdate()->first();

                // Retired first: the unique index allows one key in use per type.
                if ($current !== null) {
                    $this->db->table(self::TABLE)->where('id', $current->id)->update([
                        'in_use' => null,
                        'retired_at' => $now,
                        // A replaced signing key only verifies: drop its private half.
                        'key' => $type === self::SIGNING ? self::publicKeyOf($current->key) : $current->key,
                    ]);
                }

                $this->db->table(self::TABLE)->insert($this->row($type, self::generate($type), $now));

                $retired = $this->db->table(self::TABLE)->where('type', $type)->whereNull('in_use');

                if (! $revokeReplaced) {
                    $retired->where('retired_at', '<', $this->retiredSince($type));
                }

                $retired->delete();
            }
        }));

        $this->forget();
    }

    public function hasStoredKeys(string $type): bool
    {
        return $this->db->table(self::TABLE)->where('type', $type)->exists();
    }

    /**
     * Deletes the stored keys of the types set in config.php. Servers still
     * without them in config.php would make new ones.
     *
     * @return list<string> The types deleted.
     */
    public function deleteStoredKeys(): array
    {
        $types = array_values(array_filter(array_keys(self::CONFIG), $this->configured(...)));

        if ($types !== []) {
            $this->db->table(self::TABLE)->whereIn('type', $types)->delete();
        }

        $this->forget();

        return $types;
    }

    public static function generate(string $type): string
    {
        return match ($type) {
            self::SIGNING => self::generatePrivateKey(),
            self::ENCRYPTION => Key::createNewRandomKey()->saveToAsciiSafeString(),
        };
    }

    public static function publicKeyOf(string $pem): string
    {
        $key = \openssl_pkey_get_private($pem) ?: \openssl_pkey_get_public($pem);
        $details = $key === false ? false : \openssl_pkey_get_details($key);

        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || ! isset($details['key'])) {
            throw new RuntimeException('Not an RSA key in PEM format.');
        }

        return $details['key'];
    }

    /**
     * A signing key's ID is its `kid` in tokens and the JWKS.
     */
    public static function idOf(string $type, string $key): string
    {
        return substr(hash('sha256', $type === self::SIGNING ? self::publicKeyOf($key) : $key), 0, 16);
    }

    /**
     * @return non-empty-list<array{id: string, key: string}> The one in use first.
     */
    protected function keys(string $type): array
    {
        if (! isset($this->loaded[$type])) {
            $this->loaded[$type] = $this->configuredKeys($type) ?? $this->storedKeys($type);
            $this->forgetLegacySettings($type);
        }

        return $this->loaded[$type];
    }

    /**
     * @return non-empty-list<array{id: string, key: string}>|null
     */
    protected function configuredKeys(string $type): ?array
    {
        [$current, $previous] = self::CONFIG[$type];
        $config = $this->config['oauth_provider'];

        if (! is_array($config) || ! array_key_exists($current, $config)) {
            return null;
        }

        $keys = [$current => $config[$current]];

        foreach ((array) ($config[$previous] ?? []) as $index => $key) {
            $keys["{$previous}.$index"] = $key;
        }

        return array_values(array_map(function (string $name) use ($keys, $type, $current): array {
            $key = $keys[$name];

            // Most likely an environment variable that isn't set.
            if (! is_string($key) || trim($key) === '') {
                throw new RuntimeException("oauth_provider.$name in config.php is empty.");
            }

            if (($expected = self::expectedKey($type, $key, $name === $current)) !== null) {
                throw new RuntimeException("oauth_provider.$name in config.php is not $expected.");
            }

            return ['id' => self::idOf($type, $key), 'key' => $key];
        }, array_keys($keys)));
    }

    /**
     * @return string|null What the key should be, or null when it is.
     */
    protected static function expectedKey(string $type, string $key, bool $signs): ?string
    {
        if ($type === self::ENCRYPTION) {
            try {
                Key::loadFromAsciiSafeString($key);

                return null;
            } catch (BadFormatException|EnvironmentIsBrokenException) {
                return 'an encryption key such as `php flarum oauth:keys:generate` makes';
            }
        }

        $resource = \openssl_pkey_get_private($key) ?: ($signs ? false : \openssl_pkey_get_public($key));
        $details = $resource === false ? false : \openssl_pkey_get_details($resource);

        // lcobucci/jwt refuses shorter RSA keys.
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
            return $signs ? 'an RSA private key of at least 2048 bits in PEM format' : 'an RSA key of at least 2048 bits in PEM format';
        }

        return null;
    }

    /**
     * @return non-empty-list<array{id: string, key: string}>
     */
    protected function storedKeys(string $type): array
    {
        $this->stored ??= $this->query();

        if (! self::inUse($this->stored, $type)) {
            $this->store($this->stored);
            $this->stored = $this->query();
        }

        if (! self::inUse($this->stored, $type)) {
            throw new RuntimeException("Could not store the OAuth $type key.");
        }

        return array_map(fn (array $key): array => ['id' => $key['id'], 'key' => $key['key']], $this->stored[$type]);
    }

    /**
     * Stores a key of each type that has none in use: taken over from an
     * earlier version or, failing that, newly generated. Every type at once,
     * so all come from the same server's storage, and none if one can't.
     *
     * @param array<string, list<array{id: string, key: string, in_use: bool}>> $stored
     */
    protected function store(array $stored): void
    {
        $now = Carbon::now();
        $rows = [];

        foreach (array_keys(self::CONFIG) as $type) {
            if (! $this->configured($type) && ! self::inUse($stored, $type)) {
                $rows[] = $this->row($type, $this->legacyKey($type) ?? self::generate($type), $now);
            }
        }

        // When servers race to store the first keys, the first one wins and
        // the others use them.
        if ($rows !== []) {
            $this->write(fn () => $this->db->table(self::TABLE)->insertOrIgnore($rows));
        }
    }

    /**
     * Of each type, the key in use, if any, then those replaced within their
     * lifetime.
     *
     * @return array<string, list<array{id: string, key: string, in_use: bool}>>
     */
    protected function query(): array
    {
        // From the primary: a replica may lag behind a key another server just stored.
        $rows = $this->db->table(self::TABLE)
            ->useWritePdo()
            ->where(function ($query): void {
                foreach (array_keys(self::CONFIG) as $type) {
                    $query->orWhere(fn ($query) => $query
                        ->where('type', $type)
                        ->where(fn ($query) => $query
                            ->where('in_use', true)
                            ->orWhere('retired_at', '>=', $this->retiredSince($type))));
                }
            })
            ->get(['id', 'type', 'key', 'in_use', 'retired_at'])
            ->all();

        // In PHP: databases sort NULLs differently.
        usort($rows, fn (object $a, object $b): int => [(bool) $b->in_use, (string) $b->retired_at] <=> [(bool) $a->in_use, (string) $a->retired_at]);

        $keys = array_fill_keys(array_keys(self::CONFIG), []);

        foreach ($rows as $row) {
            $keys[$row->type][] = ['id' => $row->id, 'key' => $row->key, 'in_use' => (bool) $row->in_use];
        }

        return $keys;
    }

    /**
     * @param array<string, list<array{id: string, key: string, in_use: bool}>> $stored
     */
    protected static function inUse(array $stored, string $type): bool
    {
        return $stored[$type][0]['in_use'] ?? false;
    }

    protected function retiredSince(string $type): Carbon
    {
        return Carbon::now()->sub(new DateInterval(self::RETIRED_KEY_LIFETIME[$type]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(string $type, string $key, Carbon $now): array
    {
        return ['id' => self::idOf($type, $key), 'type' => $type, 'key' => $key, 'in_use' => true, 'created_at' => $now];
    }

    /**
     * Database errors carry the query's bindings, which here are keys: keep
     * them out of logs and error pages.
     */
    protected function write(callable $write): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            throw new RuntimeException("Could not store the OAuth keys (SQLSTATE {$e->getCode()}).");
        }
    }

    /**
     * The key an earlier version kept in storage/oauth-provider or, before
     * that, in the settings. The files are left alone: during a rolling
     * deploy, servers still on the earlier version read them.
     */
    protected function legacyKey(string $type): ?string
    {
        [$file, $setting] = $type === self::SIGNING
            ? [self::PRIVATE_KEY_FILE, self::PRIVATE_KEY_SETTING]
            : [self::ENCRYPTION_KEY_FILE, self::ENCRYPTION_KEY_SETTING];

        $key = $this->read($file);
        $source = $this->directory().'/'.$file;

        if ($key === null) {
            $key = $this->settings->get($setting);
            $source = "the $setting setting";
        }

        if (! is_string($key) || $key === '') {
            return null;
        }

        // Stored, a damaged key would take precedence over a repaired file.
        if (($expected = self::expectedKey($type, $key, true)) !== null) {
            throw new RuntimeException("The OAuth key in $source is not $expected. Restore it from a backup, or delete it to start over with new keys, which invalidates every token.");
        }

        return $key;
    }

    protected function forgetLegacySettings(string $type): void
    {
        $settings = $type === self::SIGNING
            ? [self::PRIVATE_KEY_SETTING, self::PUBLIC_KEY_SETTING]
            : [self::ENCRYPTION_KEY_SETTING];

        foreach ($settings as $setting) {
            if ($this->settings->get($setting) !== null) {
                $this->settings->delete($setting);
            }
        }
    }

    protected function directory(): string
    {
        return $this->paths->storage.'/oauth-provider';
    }

    /**
     * A key that may exist but can't be read is an error, not a missing key:
     * replacing it would invalidate every token it issued. That happens when
     * a command runs as another user than the web server, which owns the
     * directory and its files.
     */
    protected function read(string $file): ?string
    {
        $directory = $this->directory();
        $path = "$directory/$file";

        // A file in a directory that can't be traversed looks missing.
        foreach ([dirname($directory), $directory] as $ancestor) {
            if (is_dir($ancestor) && ! is_executable($ancestor)) {
                throw $this->unreadable($ancestor);
            }
        }

        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw $this->unreadable($path);
        }

        return $contents === '' ? null : $contents;
    }

    protected function unreadable(string $path): RuntimeException
    {
        return new RuntimeException("Could not read $path, which may hold OAuth keys. Run this as the web server's user.");
    }

    protected static function generatePrivateKey(): string
    {
        $resource = \openssl_pkey_new([
            'digest_alg' => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($resource === false) {
            throw new RuntimeException('Failed to generate RSA key pair: '.\openssl_error_string());
        }

        if (! \openssl_pkey_export($resource, $privateKey)) {
            throw new RuntimeException('Failed to export RSA private key: '.\openssl_error_string());
        }

        return $privateKey;
    }
}
