<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Settings;

use Closure;
use Flarum\Forum\Branding\ShortName;
use Flarum\Forum\Branding\SplashScreen;
use Flarum\Forum\Branding\WebManifest;
use Flarum\Foundation\AbstractValidator;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;

class SettingsValidator extends AbstractValidator
{
    /**
     * Entries in the default DB settings table are limited to 65,000
     * characters. We validate against this to avoid confusing errors.
     */
    public const MAX_LENGTH = 65000;

    /**
     * These rules apply to all attributes, alongside the length limit.
     */
    protected array $globalRules = [];

    protected array $rules = [
        'forum_short_name' => ['max:'.ShortName::MAX_LENGTH],
        'splash_screen_background' => ['nullable', 'regex:'.SplashScreen::BACKGROUND_PATTERN],
        'search_min_length' => ['required', 'integer', 'min:1'],
        'app_start_page' => ['nullable'],
    ];

    public function __construct(Factory $validator, TranslatorInterface $translator, protected Container $container)
    {
        parent::__construct($validator, $translator);
    }

    protected function makeValidator(array $attributes): Validator
    {
        // Apply global rules first. Laravel's `max` would compare the number instead of its
        // length once a key has a numeric rule, so the length limit is a rule of its own.
        $rules = array_map(fn () => [...$this->globalRules, $this->maxLength(...)], $attributes);

        // Apply attribute specific rules.
        foreach ($rules as $key => $value) {
            $rules[$key] = array_merge($value, $this->rules[$key] ?? []);
        }

        // Built only when it's saved: it looks at the forum's routes.
        if (array_key_exists('app_start_page', $rules)) {
            $rules['app_start_page'][] = function (string $attribute, mixed $value, Closure $fail) {
                if (! is_string($value) || ! $this->container->make(WebManifest::class)->isStartPage($value)) {
                    $fail('validation.in')->translate();
                }
            };
        }

        // Escape dots so `vendor-ext.key` isn't read as a nested path, and append these rules after
        // the callbacks: a callback's `vendor-ext\.key` rules would otherwise collide with them.
        $dottedRules = [];

        foreach ($rules as $key => $value) {
            if (str_contains($key, '.')) {
                $dottedRules[str_replace('.', '\.', $key)] = $value;
                unset($rules[$key]);
            }
        }

        $validator = $this->validator->make($attributes, $rules, $this->getMessages());

        foreach ($this->configuration as $callable) {
            $callable($this, $validator);
        }

        if ($dottedRules) {
            // Not `appendRules()`: its `array_merge_recursive()` renumbers numeric setting keys.
            $merged = $validator->getRulesWithoutPlaceholders();

            foreach ($dottedRules as $key => $value) {
                $merged[$key] = array_merge($merged[$key] ?? [], $value);
            }

            $validator->setRules($merged);
        }

        return $validator;
    }

    protected function maxLength(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && mb_strlen($value) > self::MAX_LENGTH) {
            // Translations are ICU MessageFormat, which doesn't fill Laravel's `:max` placeholder.
            $fail(str_replace(':max', (string) self::MAX_LENGTH, $this->translator->trans('validation.max.string')));
        }
    }
}
