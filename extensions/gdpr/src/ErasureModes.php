<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr;

use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Settings\SettingsRepositoryInterface;

class ErasureModes
{
    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
    }

    /**
     * @return string[]
     */
    public function enabled(): array
    {
        return array_values(array_filter(
            [ErasureRequest::MODE_ANONYMIZATION, ErasureRequest::MODE_DELETION],
            // A switch that is off is saved as a string, so it is not false.
            fn (string $mode): bool => (bool) $this->settings->get("flarum-gdpr.allow-$mode")
        ));
    }

    /**
     * Null if it is disabled: the other mode is not what the admin chose.
     */
    public function default(): ?string
    {
        $default = $this->settings->get('flarum-gdpr.default-erasure');

        return in_array($default, $this->enabled(), true) ? $default : null;
    }
}
