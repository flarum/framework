<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket;

use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @property string $serverHost
 * @property int $serverPort
 * @property string $jsClientHost
 * @property int $jsClientPort
 * @property bool $jsClientSecure
 * @property string $phpClientHost
 * @property int $phpClientPort
 * @property bool $phpClientSecure
 * @property int $phpClientTimeout
 * @property int $maxConnections
 * @property int $maxChannelsPerConnection
 * @property int $maxMessageSize
 * @property int $maxClientEventsPerSecond
 * @property string $appKey
 * @property string $appSecret
 */
class Settings implements Arrayable
{
    protected ?array $settings = null;
    protected array $defaults;

    private const APP_SECRET_KEY = 'flarum-realtime.app-secret';

    public function __construct(
        private readonly Config $config,
        private readonly SettingsRepositoryInterface $settingsRepository,
        private readonly ConnectionInterface $database
    ) {
        $this->defaults = $this->defaults();
    }

    private function defaults(): array
    {
        $host = trim(parse_url($this->config->url(), PHP_URL_HOST));
        $secure = parse_url($this->config->url(), PHP_URL_SCHEME) === 'https';

        // Some sane defaults.
        $defaults = [
            'server-host' => '0.0.0.0',
            'server-port' => 6001,
            'js-client-host' => $host,
            'js-client-port' => 6001,
            'js-client-secure' => $secure,
            'php-client-host' => $host,
            'php-client-port' => 6001,
            'php-client-secure' => $secure,
            'php-client-timeout' => 3,
            'max-connections' => 1000,
            // A hard ceiling on how many channels one socket may hold, so an
            // unauthenticated client cannot grow the server's channel registry
            // without bound. A real client holds a small fixed set — its user
            // channel, the public and presence channels, the open discussion's
            // typing channels, and one per restricted tag it can see — so even
            // on a forum with dozens of restricted tags this leaves wide
            // headroom, while still containing abuse.
            'max-channels-per-connection' => 100,
            // In kilobytes. Pusher allows client events of 10.
            'max-message-size' => 16,
            // Per connection, as on Pusher. A typing client sends one every 2 seconds.
            'max-client-events-per-second' => 10,
            'app-key' => md5($host),
            'app-secret' => null,
        ];

        // Override anything being set in the `config.php` under `websocket`.
        foreach ($defaults as $key => $default) {
            $defaults[$key] = $this->config->offsetGet("websocket.$key") ?? $default;
        }

        $defaults['app-secret'] ??= $this->storedAppSecret();

        return $defaults;
    }

    private function storedAppSecret(): string
    {
        $secret = $this->settingsRepository->get(self::APP_SECRET_KEY);

        if (is_string($secret) && $secret !== '') {
            return $secret;
        }

        // The migration stores it; this covers code that runs before `migrate`
        // (which itself boots this). Write only where no valid value exists, then
        // re-read from the primary, so concurrent processes share one secret.
        $generated = bin2hex(random_bytes(32));
        $this->database->table('settings')->insertOrIgnore(['key' => self::APP_SECRET_KEY, 'value' => $generated]);
        $this->database->table('settings')
            ->where('key', self::APP_SECRET_KEY)
            ->where(fn ($query) => $query->whereNull('value')->orWhere('value', ''))
            ->update(['value' => $generated]);

        $secret = (string) $this->database->table('settings')->useWritePdo()->where('key', self::APP_SECRET_KEY)->value('value');

        if ($secret !== '') {
            // Bring a settings cache that was loaded before the write up to date.
            $this->settingsRepository->set(self::APP_SECRET_KEY, $secret);
        }

        return $secret;
    }

    public function use(array $settings): void
    {
        $this->settings = $settings;
    }

    protected function rules(): array
    {
        return [
            'server-host' => 'required|string',
            'server-port' => 'required|int',
            'js-client-host' => 'required|string',
            'js-client-port' => 'required|int',
            'js-client-secure' => 'bool|nullable',
            'php-client-host' => 'required|string',
            'php-client-port' => 'required|int',
            'php-client-secure' => 'bool|nullable',
            'php-client-timeout' => 'required|int|min:1',
            'max-connections' => 'required|int|min:1',
            'max-channels-per-connection' => 'required|int|min:1',
            'max-message-size' => 'required|int|min:1',
            'max-client-events-per-second' => 'required|int|min:1',
            'app-key' => 'required|string',
            'app-secret' => 'required|string'
        ];
    }

    public function __get(string $name): mixed
    {
        $name = Str::snake($name, '-');

        return Arr::get($this->toArray(), $name);
    }

    public function toArray()
    {
        $config = [];

        foreach ($this->rules() as $key => $_) {
            $config[$key] = $this->settings[$key]
                ?? Arr::get($this->defaults, $key);
        }

        $this->validate($config);

        return $config;
    }

    protected function validate(array $settings): void
    {
        /** @var Factory $validator */
        $validator = resolve(Factory::class);

        $validate = $validator->make($settings, $this->rules());

        try {
            $validate->validate();
        } catch (ValidationException $e) {
            throw new \InvalidArgumentException(join('\n', Arr::flatten($e->validator->errors()->getMessages())));
        }
    }
}
