<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Settings;

use Closure;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Entries in the default DB settings table are limited to 65,000 characters.
 * We validate against this to avoid confusing errors.
 *
 * Laravel's `max` would compare the number instead once a key has a numeric rule,
 * so this only counts the characters of string values.
 */
class MaxSettingLength implements ValidationRule
{
    public const MAX_LENGTH = 65000;

    /**
     * Run for whitespace-only values too, which Laravel skips for other rules.
     */
    public bool $implicit = true;

    public function __construct(
        protected TranslatorInterface $translator
    ) {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && mb_strlen($value) > self::MAX_LENGTH) {
            // Translations are ICU MessageFormat, which doesn't fill Laravel's `:max` placeholder.
            $fail(str_replace(':max', (string) self::MAX_LENGTH, $this->translator->trans('validation.max.string')));
        }
    }
}
