<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Frontend\ExternalAssets;

use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use InvalidArgumentException;

class ExternalAssetManager
{
    public const OVERRIDES_SETTING = 'external_assets_overrides';

    public const TYPE_SCRIPT = 'script';
    public const TYPE_STYLE = 'style';
    public const TYPE_JSON = 'json';
    public const TYPE_ASSET = 'asset';

    private const VALID_FRONTENDS = ['forum', 'admin'];

    /** @var array<string, array<string, mixed>> */
    protected array $definitions = [];

    /** @var array<string, array<int, array<string, string>>> */
    protected array $codeFallbacks = [];

    /** @var array<string, array<int, array<string, string>>> */
    protected array $codeOverrides = [];

    protected ?int $defaultTimeout = null;

    /** @var array<string, array<string, array<string, mixed>>> */
    protected array $resolvedByFrontend = [];

    public function __construct(
        protected Config $config,
        protected ?SettingsRepositoryInterface $settings = null
    ) {
    }

    public function configOverride(): bool
    {
        return $this->config->externalAssets() !== [];
    }

    public static function assertSafeUrl(string $url): void
    {
        if ($url === '' || trim($url) !== $url || preg_match('/[\x00-\x1f\x7f]/', $url)) {
            throw new InvalidArgumentException("Invalid external asset URL: '$url'.");
        }

        if (! preg_match('#^(?:https?://|/(?!/))#i', $url)) {
            throw new InvalidArgumentException("External asset URL must use http://, https://, or a root-relative path: '$url'.");
        }
    }

    /**
     * @param string|array<mixed> $input
     * @return array<int, array<string, string>>
     */
    public static function normalizeSources(string|array $input): array
    {
        if (is_string($input)) {
            $url = trim($input);
            self::assertSafeUrl($url);

            return [['url' => $url]];
        }

        if ($input === []) {
            throw new InvalidArgumentException('External asset sources must not be empty.');
        }

        $items = array_key_exists('url', $input) ? [$input] : array_values($input);
        $sources = [];

        foreach ($items as $entry) {
            if (is_string($entry)) {
                $url = trim($entry);
                self::assertSafeUrl($url);
                $sources[] = ['url' => $url];
                continue;
            }

            if (! is_array($entry) || ! isset($entry['url']) || ! is_string($entry['url'])) {
                throw new InvalidArgumentException('Each external asset source must be a URL string or an array with a string "url" key.');
            }

            $url = trim($entry['url']);
            self::assertSafeUrl($url);
            $source = ['url' => $url];

            $integrity = isset($entry['integrity']) && is_string($entry['integrity']) ? trim($entry['integrity']) : '';
            if ($integrity !== '') {
                $source['integrity'] = $integrity;
            }

            $crossOrigin = isset($entry['crossOrigin']) && is_string($entry['crossOrigin']) ? trim($entry['crossOrigin']) : '';
            if ($crossOrigin !== '') {
                $source['crossOrigin'] = $crossOrigin;
            } elseif (isset($source['integrity'])) {
                $source['crossOrigin'] = 'anonymous';
            }

            $sources[] = $source;
        }

        return $sources;
    }

    public static function validateOverridesJson(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === '{}') {
            return null;
        }

        if (! is_string($value)) {
            return 'External asset overrides must be a JSON object.';
        }

        $decoded = json_decode($value, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return 'External asset overrides must be valid JSON.';
        }

        if ($decoded !== [] && array_is_list($decoded)) {
            return 'External asset overrides must be a JSON object keyed by asset ID.';
        }

        foreach ($decoded as $id => $sources) {
            if (! is_string($id) || trim($id) === '' || preg_match('/[\x00-\x1f\x7f]/', $id)) {
                return 'External asset override IDs must be non-empty strings.';
            }

            if (! is_string($sources) && ! is_array($sources)) {
                return "Invalid override sources for external asset '$id'.";
            }

            try {
                self::normalizeSources($sources);
            } catch (InvalidArgumentException $e) {
                return $e->getMessage();
            }
        }

        return null;
    }

    /**
     * @param string|array<mixed> $sources
     * @param array<string, mixed> $options
     */
    public function register(
        string $id,
        string $type,
        string|array $sources,
        array $options = [],
        ?string $extensionId = null
    ): void {
        if ($id === '' || trim($id) !== $id || preg_match('/[\x00-\x1f\x7f]/', $id)) {
            throw new InvalidArgumentException("Invalid external asset id: '$id'.");
        }

        if (! preg_match('/^[a-z][a-z0-9_-]*$/', $type)) {
            throw new InvalidArgumentException("Invalid external asset type '$type' for '$id'. Expected a lowercase identifier (e.g. 'script', 'style', 'json', 'asset', 'wasm').");
        }

        $frontends = isset($options['frontends']) && is_array($options['frontends'])
            ? array_values(array_unique($options['frontends']))
            : self::VALID_FRONTENDS;

        if ($frontends === []) {
            throw new InvalidArgumentException("External asset '$id' must target at least one frontend.");
        }

        foreach ($frontends as $frontend) {
            if (! in_array($frontend, self::VALID_FRONTENDS, true)) {
                throw new InvalidArgumentException("Invalid frontend '$frontend' for external asset '$id'.");
            }
        }

        $timeout = isset($options['timeout']) && is_int($options['timeout']) ? $options['timeout'] : null;
        if ($timeout !== null && $timeout <= 0) {
            throw new InvalidArgumentException("Timeout for external asset '$id' must be a positive integer.");
        }

        $this->definitions[$id] = [
            'id' => $id,
            'type' => $type,
            'sources' => self::normalizeSources($sources),
            'frontends' => $frontends,
            'global' => isset($options['global']) && is_string($options['global']) && $options['global'] !== '' ? $options['global'] : null,
            'timeout' => $timeout,
            'module' => (bool) ($options['module'] ?? false),
            'label' => isset($options['label']) && is_string($options['label']) && $options['label'] !== '' ? $options['label'] : null,
            'extension' => isset($options['extension']) && is_string($options['extension']) && $options['extension'] !== ''
                ? $options['extension']
                : $extensionId,
        ];
        $this->resolvedByFrontend = [];
    }

    /**
     * Append one or more default fallback sources to an external asset.
     *
     * @param string|array<mixed> $sources
     */
    public function addFallback(string $id, string|array $sources): void
    {
        $normalized = self::normalizeSources($sources);
        $this->codeFallbacks[$id] = self::deduplicateSources(
            array_merge($this->codeFallbacks[$id] ?? [], $normalized)
        );
        $this->resolvedByFrontend = [];
    }

    /**
     * @param string|array<mixed> $sources
     */
    public function override(string $id, string|array $sources): void
    {
        $this->codeOverrides[$id] = self::normalizeSources($sources);
        $this->resolvedByFrontend = [];
    }

    public function setDefaultTimeout(?int $timeoutMs): void
    {
        if ($timeoutMs !== null && $timeoutMs <= 0) {
            throw new InvalidArgumentException('External asset default timeout must be a positive integer.');
        }

        $this->defaultTimeout = $timeoutMs;
        $this->resolvedByFrontend = [];
    }

    /**
     * Return a compact frontend payload, or null when nothing is configured
     * so pages without external assets carry zero extra JSON overhead.
     *
     * @return array<string, mixed>|null
     */
    public function toFrontendPayload(string $frontend): ?array
    {
        $assets = $this->resolvedAssetsFor($frontend);
        $timeout = $this->activeTimeout();

        if ($assets === [] && $timeout === null) {
            return null;
        }

        $payload = [];

        if ($assets !== []) {
            $payload['assets'] = $assets;
        }

        if ($timeout !== null) {
            $payload['timeout'] = $timeout;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function toAdminPayload(): array
    {
        $byConfig = $this->configOverride();

        $assets = [];
        foreach ($this->definitions as $id => $definition) {
            $defaultSources = $this->codeOverrides[$id] ?? $this->defaultSourcesFor($id, $definition);

            $assets[] = [
                'id' => $definition['id'],
                'type' => $definition['type'],
                'label' => $definition['label'],
                'extension' => $definition['extension'],
                'frontends' => $definition['frontends'],
                'defaultSources' => $defaultSources,
            ];
        }

        $payload = [
            'assets' => $assets,
            'byConfig' => $byConfig,
        ];

        if ($byConfig) {
            $payload['config'] = [
                'overrides' => $this->activeOverrides(),
                'timeout' => $this->activeTimeout(),
            ];
        }

        return $payload;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function resolvedAssetsFor(string $frontend): array
    {
        if (isset($this->resolvedByFrontend[$frontend])) {
            return $this->resolvedByFrontend[$frontend];
        }

        $overrides = $this->activeOverrides();
        $resolved = [];

        foreach ($this->definitions as $id => $definition) {
            if (! in_array($frontend, $definition['frontends'], true)) {
                continue;
            }

            $baseSources = $overrides[$id] ?? $this->defaultSourcesFor($id, $definition);
            $entry = [
                'id' => $definition['id'],
                'type' => $definition['type'],
                'sources' => self::deduplicateSources($baseSources),
            ];

            if ($definition['global'] !== null) {
                $entry['global'] = $definition['global'];
            }

            if ($definition['timeout'] !== null) {
                $entry['timeout'] = $definition['timeout'];
            }

            if ($definition['module']) {
                $entry['module'] = true;
            }

            $resolved[$id] = $entry;
        }

        $this->resolvedByFrontend[$frontend] = $resolved;

        return $resolved;
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<int, array<string, string>>
     */
    protected function defaultSourcesFor(string $id, array $definition): array
    {
        return self::deduplicateSources(
            array_merge($definition['sources'], $this->codeFallbacks[$id] ?? [])
        );
    }

    protected function activeTimeout(): ?int
    {
        $config = $this->config->externalAssets();

        if ($this->configOverride() && isset($config['timeout']) && is_int($config['timeout']) && $config['timeout'] > 0) {
            return $config['timeout'];
        }

        return $this->defaultTimeout;
    }

    /**
     * @return array<string, array<int, array<string, string>>>
     */
    protected function activeOverrides(): array
    {
        if ($this->configOverride()) {
            $config = $this->config->externalAssets();

            return isset($config['overrides']) && is_array($config['overrides'])
                ? self::parseOverrides($config['overrides'])
                : [];
        }

        $overrides = $this->codeOverrides;
        $raw = $this->settings?->get(self::OVERRIDES_SETTING);

        if (is_string($raw) && $raw !== '' && $raw !== '{}') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach (self::parseOverrides($decoded, skipInvalid: true) as $id => $sources) {
                    $overrides[$id] = $sources;
                }
            }
        }

        return $overrides;
    }

    /**
     * @param array<mixed> $raw
     * @return array<string, array<int, array<string, string>>>
     */
    private static function parseOverrides(array $raw, bool $skipInvalid = false): array
    {
        $overrides = [];

        foreach ($raw as $id => $sources) {
            if (! is_string($id) || trim($id) === '') {
                continue;
            }

            if (is_string($sources) || is_array($sources)) {
                try {
                    $overrides[$id] = self::normalizeSources($sources);
                } catch (InvalidArgumentException $e) {
                    if (! $skipInvalid) {
                        throw $e;
                    }
                }
            }
        }

        return $overrides;
    }

    /**
     * @param array<int, array<string, string>> $sources
     * @return array<int, array<string, string>>
     */
    private static function deduplicateSources(array $sources): array
    {
        $result = [];
        $seen = [];

        foreach ($sources as $source) {
            if (isset($seen[$source['url']])) {
                continue;
            }

            $seen[$source['url']] = true;
            $result[] = $source;
        }

        return $result;
    }
}
