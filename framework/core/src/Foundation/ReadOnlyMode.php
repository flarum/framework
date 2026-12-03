<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Foundation;

use Closure;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Psr\Http\Message\ServerRequestInterface;

class ReadOnlyMode
{
    public const EXEMPT_ADMINS_SETTING = 'read_only_exempt_admins';

    /**
     * `can…` attributes whose verb is one of these, such as `canViewFlags` or
     * `canUseDeck`, say what the actor can see or open, not change.
     */
    protected const READ_VERBS = ['View', 'Search', 'See', 'Use'];

    /**
     * @param array<string, array<string, array<callable|class-string|null>>> $routes frontend => route name => conditions, any of which lets it through
     * @param string[] $attributes
     */
    public function __construct(
        protected MaintenanceMode $maintenance,
        protected SettingsRepositoryInterface $settings,
        protected Container $container,
        protected array $routes,
        protected array $attributes,
    ) {
    }

    public function active(): bool
    {
        return $this->maintenance->inReadOnlyMode();
    }

    public function appliesTo(User $actor): bool
    {
        if (! $this->active()) {
            return false;
        }

        return ! ($actor->isAdmin() && $this->settings->get(self::EXEMPT_ADMINS_SETTING));
    }

    /**
     * Whether a `can…` attribute is serialized as false, so the frontend hides what it offers.
     */
    public function hidesAttribute(string $name): bool
    {
        if (! preg_match('/^can([A-Z][a-z]*)/', $name, $match) || in_array($name, $this->attributes, true)) {
            return false;
        }

        return ! in_array($match[1], self::READ_VERBS, true);
    }

    public function allowsRequest(string $frontend, ServerRequestInterface $request, User $actor): bool
    {
        $routeName = $request->getAttribute('routeName');

        if (! is_string($routeName)) {
            return false;
        }

        foreach ($this->routes[$frontend][$routeName] ?? [] as $condition) {
            if ($condition === null || ContainerUtil::wrapCallback($condition, $this->container)($request, $actor)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A route condition for JSON:API updates that may only change the given
     * attributes, such as a read marker, and no relationships.
     *
     * @param string[] $attributes
     */
    public static function onlyAttributes(array $attributes): Closure
    {
        return function (ServerRequestInterface $request) use ($attributes): bool {
            $data = ((array) $request->getParsedBody())['data'] ?? null;

            if (! is_array($data) || ! empty($data['relationships'])) {
                return false;
            }

            $given = array_keys((array) ($data['attributes'] ?? []));

            return $given !== [] && array_diff($given, $attributes) === [];
        };
    }
}
