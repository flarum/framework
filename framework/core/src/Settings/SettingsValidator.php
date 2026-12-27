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
use Flarum\Mail\EmailLogo;
use Illuminate\Contracts\Container\Container;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;

class SettingsValidator extends AbstractValidator
{
    /**
     * Far longer lengths fail every request: the dates they give are out of the database's range.
     */
    protected const MAX_SESSION_YEARS = 100;

    /**
     * These rules apply to all attributes, alongside MaxSettingLength.
     */
    protected array $globalRules = [];

    protected array $rules = [
        'forum_short_name' => ['max:'.ShortName::MAX_LENGTH],
        'splash_screen_background' => ['nullable', 'regex:'.SplashScreen::BACKGROUND_PATTERN],
        EmailLogo::HEIGHT_KEY => ['integer', 'between:'.EmailLogo::MIN_DISPLAY_HEIGHT.','.EmailLogo::MAX_DISPLAY_HEIGHT],
        'search_min_length' => ['required', 'integer', 'min:1'],
        'app_start_page' => ['nullable'],
        'session.lifetime' => ['integer', 'between:1,'.self::MAX_SESSION_YEARS * 365 * 24 * 60],
        'database-queue.retries' => ['integer', 'min:1'],
        'database-queue.memory' => ['integer', 'min:32'],
        'database-queue.timeout' => ['integer', 'min:1'],
        'database-queue.rest' => ['integer', 'min:0'],
        'database-queue.backoff' => ['integer', 'min:0'],
    ];

    /**
     * For `session.tokens.<type>`: extensions can add token types.
     */
    protected array $tokenLifetimeRules = ['integer', 'between:0,'.self::MAX_SESSION_YEARS * 365 * 24 * 60 * 60];

    public function __construct(Factory $validator, TranslatorInterface $translator, protected Container $container)
    {
        parent::__construct($validator, $translator);
    }

    protected function makeValidator(array $attributes): Validator
    {
        $rules = array_map(fn (): array => [...$this->globalRules, new MaxSettingLength($this->translator)], $attributes);

        // Apply attribute specific rules.
        foreach ($rules as $key => $value) {
            $specific = str_starts_with($key, 'session.tokens.') ? $this->tokenLifetimeRules : [];

            $rules[$key] = array_merge($value, $this->rules[$key] ?? $specific);
        }

        // Built only when it's saved: it looks at the forum's routes.
        if (array_key_exists('app_start_page', $rules)) {
            $rules['app_start_page'][] = function (string $attribute, mixed $value, Closure $fail): void {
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

        if ($dottedRules !== []) {
            // Not `appendRules()`: its `array_merge_recursive()` renumbers numeric setting keys.
            $merged = $validator->getRulesWithoutPlaceholders();

            foreach ($dottedRules as $key => $value) {
                $merged[$key] = array_merge($merged[$key] ?? [], $value);
            }

            $validator->setRules($merged);
        }

        return $validator;
    }
}
