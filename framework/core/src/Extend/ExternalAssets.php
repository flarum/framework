<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extend;

use Flarum\Extension\Extension;
use Flarum\Frontend\ExternalAssets\ExternalAssetManager;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

class ExternalAssets implements ExtenderInterface
{
    /** @var string[] */
    private array $frontends;

    /** @var array<int, array{id: string, type: string, source: array<string, string>, options: array<string, mixed>}> */
    private array $assets = [];

    /** @var array<int, array{id: string, source: array<string, string>}> */
    private array $fallbacks = [];

    /** @var array<int, array{id: string, sources: string|array<mixed>}> */
    private array $overrides = [];

    private ?int $defaultTimeout = null;

    /**
     * @param string|null $frontend The frontend to register assets for: 'forum', 'admin', or null for both.
     */
    public function __construct(?string $frontend = null)
    {
        if ($frontend !== null && ! in_array($frontend, ['forum', 'admin'], true)) {
            throw new InvalidArgumentException("External assets frontend must be 'forum', 'admin', or null, not '$frontend'.");
        }

        $this->frontends = $frontend !== null ? [$frontend] : ['forum', 'admin'];
    }

    /**
     * Register an external JavaScript file by logical ID.
     */
    public function script(
        string $id,
        string $url,
        ?string $integrity = null,
        ?string $global = null,
        ?string $label = null,
        ?int $timeout = null,
        bool $module = false,
        ?string $crossOrigin = null
    ): self {
        return $this->addAsset(ExternalAssetManager::TYPE_SCRIPT, $id, $url, $integrity, $crossOrigin, [
            'global' => $global,
            'label' => $label,
            'timeout' => $timeout,
            'module' => $module,
            'frontends' => $this->frontends,
        ]);
    }

    /**
     * Register an external CSS stylesheet by logical ID.
     */
    public function style(
        string $id,
        string $url,
        ?string $integrity = null,
        ?string $label = null,
        ?int $timeout = null,
        ?string $crossOrigin = null
    ): self {
        return $this->addAsset(ExternalAssetManager::TYPE_STYLE, $id, $url, $integrity, $crossOrigin, [
            'label' => $label,
            'timeout' => $timeout,
            'frontends' => $this->frontends,
        ]);
    }

    /**
     * Register an external JSON resource (or `{param}` URL template) by logical ID.
     */
    public function json(
        string $id,
        string $url,
        ?string $integrity = null,
        ?string $label = null,
        ?int $timeout = null,
        ?string $crossOrigin = null
    ): self {
        return $this->addAsset(ExternalAssetManager::TYPE_JSON, $id, $url, $integrity, $crossOrigin, [
            'label' => $label,
            'timeout' => $timeout,
            'frontends' => $this->frontends,
        ]);
    }

    /**
     * Register any generic external asset or URL template (images, emoji sprites,
     * SVG base URLs, fonts, WASM, etc.) by logical ID.
     */
    public function asset(
        string $id,
        string $url,
        ?string $integrity = null,
        ?string $label = null,
        ?int $timeout = null,
        ?string $crossOrigin = null
    ): self {
        return $this->addAsset(ExternalAssetManager::TYPE_ASSET, $id, $url, $integrity, $crossOrigin, [
            'label' => $label,
            'timeout' => $timeout,
            'frontends' => $this->frontends,
        ]);
    }

    /**
     * Register an external asset with a custom loading mode (paired with a JS
     * loader registered via `Extend.ExternalAssets().loader(...)`).
     */
    public function register(
        string $type,
        string $id,
        string $url,
        ?string $integrity = null,
        ?string $label = null,
        ?int $timeout = null,
        ?string $crossOrigin = null
    ): self {
        return $this->addAsset($type, $id, $url, $integrity, $crossOrigin, [
            'label' => $label,
            'timeout' => $timeout,
            'frontends' => $this->frontends,
        ]);
    }

    /**
     * Append a fallback source URL (with optional SRI integrity) for an asset ID.
     */
    public function fallback(string $id, string $url, ?string $integrity = null, ?string $crossOrigin = null): self
    {
        $this->fallbacks[] = [
            'id' => $id,
            'source' => $this->buildSource($url, $integrity, $crossOrigin),
        ];

        return $this;
    }

    /**
     * Override a registered external asset's sources.
     *
     * @param string|array<mixed> $sources
     */
    public function override(string $id, string|array $sources): self
    {
        $this->overrides[] = compact('id', 'sources');

        return $this;
    }

    /**
     * Set the default per-source loading timeout in milliseconds.
     */
    public function timeout(int $timeoutMs): self
    {
        $this->defaultTimeout = $timeoutMs;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $extensionId = $extension?->getId();

        $container->resolving(ExternalAssetManager::class, function (ExternalAssetManager $manager) use ($extensionId) {
            if ($this->defaultTimeout !== null) {
                $manager->setDefaultTimeout($this->defaultTimeout);
            }

            foreach ($this->assets as $asset) {
                $manager->register($asset['id'], $asset['type'], [$asset['source']], $asset['options'], $extensionId);
            }

            foreach ($this->fallbacks as $fallback) {
                $manager->addFallback($fallback['id'], [$fallback['source']]);
            }

            foreach ($this->overrides as $override) {
                $manager->override($override['id'], $override['sources']);
            }
        });
    }

    /**
     * @param array<string, mixed> $options
     */
    private function addAsset(
        string $type,
        string $id,
        string $url,
        ?string $integrity,
        ?string $crossOrigin,
        array $options
    ): self {
        $this->assets[] = [
            'id' => $id,
            'type' => $type,
            'source' => $this->buildSource($url, $integrity, $crossOrigin),
            'options' => $options,
        ];

        return $this;
    }

    /**
     * @return array<string, string>
     */
    private function buildSource(string $url, ?string $integrity, ?string $crossOrigin): array
    {
        $source = ['url' => $url];

        if ($integrity !== null && $integrity !== '') {
            $source['integrity'] = $integrity;
        }

        if ($crossOrigin !== null && $crossOrigin !== '') {
            $source['crossOrigin'] = $crossOrigin;
        }

        return $source;
    }
}
