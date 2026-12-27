<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Frontend;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

/**
 * Which color schemes the forum offers, and which one a user gets.
 *
 * Extensions register their schemes in the frontend only, so this can say what
 * is turned off, but not list everything there is.
 */
class ColorSchemes
{
    /**
     * The scheme that follows the visitor's device.
     */
    public const AUTO = 'auto';

    /**
     * How a user's own choice of the "auto" scheme is stored. Their preference
     * can't hold "auto" for that: it is the preference's default, and is saved
     * along with any other preference, so it only means they never chose.
     */
    public const SYSTEM_PREFERENCE = 'system';

    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function default(): string
    {
        return $this->settings->get('color_scheme') ?: self::AUTO;
    }

    public function usersCanChoose(): bool
    {
        return (bool) $this->settings->get('allow_user_color_scheme');
    }

    /**
     * The schemes nobody can be given. The default is never one of them, nor
     * are the light and dark schemes that "auto" needs when it is the default.
     *
     * @return list<string>
     */
    public function disabled(): array
    {
        if (! $this->usersCanChoose()) {
            return [];
        }

        $stored = json_decode((string) $this->settings->get('disabled_color_schemes'), true);
        $disabled = is_array($stored) && array_is_list($stored) ? array_filter($stored, is_string(...)) : [];

        $default = $this->default();
        $followsSystem = ['light', 'dark'];

        if ($default === self::AUTO) {
            $disabled = array_diff($disabled, $followsSystem);
        } elseif (array_intersect($disabled, array_diff($followsSystem, [$default]))) {
            $disabled[] = self::AUTO;
        }

        return array_values(array_unique(array_diff($disabled, [$default])));
    }

    /**
     * The scheme a user gets: their own choice while it is on offer, or the default.
     */
    public function for(User $user): string
    {
        $preference = $user->getPreference('colorScheme');

        if (! $this->usersCanChoose() || ! is_string($preference) || in_array($preference, ['', self::AUTO], true)) {
            return $this->default();
        }

        $scheme = $preference === self::SYSTEM_PREFERENCE ? self::AUTO : $preference;

        return in_array($scheme, $this->disabled(), true) ? $this->default() : $scheme;
    }
}
