<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Settings;

use Closure;
use Cron\CronExpression;
use Flarum\Console\SchedulerManager;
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
     * These rules apply to all attributes.
     *
     * Entries in the default DB settings table are limited to 65,000
     * characters. We validate against this to avoid confusing errors.
     */
    protected array $globalRules = [
        'max:65000',
    ];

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
        // Apply global rules first.
        $rules = array_map(function () {
            return $this->globalRules;
        }, $attributes);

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

        if (array_key_exists(SchedulerManager::SETTING_TIMEZONE, $rules)) {
            $rules[SchedulerManager::SETTING_TIMEZONE][] = function (string $attribute, mixed $value, Closure $fail) {
                if (! is_string($value) || ! SchedulerManager::isValidTimezone($value)) {
                    $fail('validation.timezone')->translate();
                }
            };
        }

        if (array_key_exists(SchedulerManager::SETTING_OVERRIDES, $rules)) {
            $rules[SchedulerManager::SETTING_OVERRIDES][] = function (string $attribute, mixed $value, Closure $fail) {
                if (! is_string($value)) {
                    $fail('validation.json')->translate();

                    return;
                }

                $decoded = json_decode($value, true);

                if (! is_array($decoded)) {
                    $fail('validation.json')->translate();

                    return;
                }

                foreach ($decoded as $override) {
                    if (! is_array($override)) {
                        $fail('validation.array')->translate();

                        return;
                    }

                    if (isset($override['expression']) && $override['expression'] !== '' && (! is_string($override['expression']) || ! CronExpression::isValidExpression($override['expression']))) {
                        $fail($this->translator->trans('core.api.scheduler.invalid_expression'));

                        return;
                    }

                    if (isset($override['timezone']) && $override['timezone'] !== '' && (! is_string($override['timezone']) || ! SchedulerManager::isValidTimezone($override['timezone']))) {
                        $fail('validation.timezone')->translate();

                        return;
                    }
                }
            };
        }

        $validator = $this->validator->make($attributes, $rules, $this->getMessages());

        foreach ($this->configuration as $callable) {
            $callable($this, $validator);
        }

        return $validator;
    }
}
