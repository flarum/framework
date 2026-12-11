<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Console;

use Cron\CronExpression;
use DateTimeInterface;
use DateTimeZone;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use ReflectionClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Throwable;

/**
 * Registers scheduled console commands, tracks their extension defaults, and
 * applies administrator-configured timezone and cron schedule overrides.
 */
class SchedulerManager
{
    public const SETTING_TIMEZONE = 'scheduler.timezone';
    public const SETTING_OVERRIDES = 'scheduler.overrides';

    /** @var array<string, int>|null */
    protected static ?array $validTimezones = null;

    /**
     * @var array<string, array{
     *     id: string,
     *     command: string,
     *     args: array<int|string, mixed>,
     *     extension: ?string,
     *     overridable: bool,
     *     event: Event,
     *     defaultExpression: string,
     *     defaultRepeatSeconds: ?int,
     *     defaultTimezone: ?string,
     * }>
     */
    protected array $tasks = [];

    public function __construct(
        protected Container $container,
        protected SettingsRepositoryInterface $settings,
        protected TranslatorInterface $translator,
    ) {
    }

    /**
     * Register all scheduled entries onto the Laravel schedule and apply any
     * configured timezone or cron overrides.
     *
     * @param array<int, array{
     *     command: string,
     *     args?: array<int|string, mixed>,
     *     callback: callable,
     *     extension?: ?string,
     *     overridable?: bool,
     * }> $scheduledEntries
     */
    public function registerEvents(LaravelSchedule $schedule, array $scheduledEntries): void
    {
        $this->tasks = [];
        $commandCounts = array_count_values(array_column($scheduledEntries, 'command'));

        foreach ($scheduledEntries as $scheduled) {
            $args = $scheduled['args'] ?? [];
            $event = $schedule->command($scheduled['command'], $args);
            $initialTimezone = $this->timezoneName($event->timezone) ?? 'UTC';

            $scheduled['callback']($event);

            $afterTimezone = $this->timezoneName($event->timezone);
            $defaultTimezone = ($afterTimezone !== null && $afterTimezone !== $initialTimezone)
                ? $afterTimezone
                : null;

            $disambiguate = ($commandCounts[$scheduled['command']] ?? 0) > 1;
            $id = $this->uniqueTaskId($scheduled['command'], $args, $disambiguate);

            $this->tasks[$id] = [
                'id' => $id,
                'command' => $scheduled['command'],
                'args' => $args,
                'extension' => $scheduled['extension'] ?? null,
                'overridable' => $scheduled['overridable'] ?? true,
                'event' => $event,
                'defaultExpression' => $event->expression,
                'defaultRepeatSeconds' => $event->repeatSeconds,
                'defaultTimezone' => $defaultTimezone,
            ];
        }

        $this->applyOverrides();
    }

    /**
     * Apply the global default timezone and per-task overrides to all
     * registered schedule events. Idempotent so it can be re-run after settings
     * change in the same process.
     */
    public function applyOverrides(): void
    {
        $defaultTimezone = $this->defaultTimezone();
        $overrides = $this->getOverrides();

        foreach ($this->tasks as $id => $task) {
            $event = $task['event'];
            $override = $task['overridable'] ? ($overrides[$id] ?? []) : [];

            $expression = $override['expression'] ?? null;
            if (is_string($expression) && $expression !== '' && CronExpression::isValidExpression($expression)) {
                $event->cron($expression);
                $event->repeatSeconds = null;
            } else {
                $event->cron($task['defaultExpression']);
                $event->repeatSeconds = $task['defaultRepeatSeconds'];
            }

            $timezone = $override['timezone'] ?? null;
            if (is_string($timezone) && $timezone !== '' && self::isValidTimezone($timezone)) {
                $event->timezone($timezone);
            } else {
                $event->timezone($task['defaultTimezone'] ?? $defaultTimezone);
            }
        }
    }

    /**
     * Return metadata and next scheduled execution time for every registered task.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tasks(): array
    {
        $defaultTimezone = $this->defaultTimezone();
        $overrides = $this->getOverrides();
        $result = [];

        foreach ($this->tasks as $id => $task) {
            $event = $task['event'];
            $commandInfo = $this->resolveCommandInfo($task['command'], $event);
            $override = $task['overridable'] ? ($overrides[$id] ?? []) : [];
            $activeTimezone = $this->timezoneName($event->timezone) ?? $defaultTimezone;

            $result[] = [
                'id' => $id,
                'command' => $commandInfo['name'],
                'args' => $this->formatArgs($task['args']),
                'description' => $commandInfo['description'],
                'extension' => $task['extension'],
                'expression' => $event->expression,
                'defaultExpression' => $task['defaultExpression'],
                'timezone' => $activeTimezone,
                'defaultTimezone' => $task['defaultTimezone'],
                'overridden' => ! empty($override['expression']) || ! empty($override['timezone']),
                'overridable' => $task['overridable'],
                'withoutOverlapping' => (bool) $event->withoutOverlapping,
                'nextRunAt' => $this->nextRunAt($event),
            ];
        }

        return $result;
    }

    /**
     * Update or reset the schedule override for a registered task.
     *
     * @throws ValidationException
     */
    public function updateTask(string $id, ?string $expression = null, ?string $timezone = null, bool $reset = false): void
    {
        if (! isset($this->tasks[$id])) {
            throw new ValidationException([
                'id' => $this->translator->trans('core.api.scheduler.task_not_found'),
            ]);
        }

        if (! $this->tasks[$id]['overridable']) {
            throw new ValidationException([
                'id' => $this->translator->trans('core.api.scheduler.task_locked'),
            ]);
        }

        $overrides = $this->getOverrides();

        if ($reset) {
            unset($overrides[$id]);
        } else {
            $expression = $expression !== null ? trim($expression) : null;
            $timezone = $timezone !== null ? trim($timezone) : null;

            if ($expression !== null && $expression !== '' && ! CronExpression::isValidExpression($expression)) {
                throw new ValidationException([
                    'expression' => $this->translator->trans('core.api.scheduler.invalid_expression'),
                ]);
            }

            if ($timezone !== null && $timezone !== '' && ! self::isValidTimezone($timezone)) {
                throw new ValidationException([
                    'timezone' => $this->translator->trans('core.api.scheduler.invalid_timezone'),
                ]);
            }

            $entry = [];

            if ($expression !== null && $expression !== '' && $expression !== $this->tasks[$id]['defaultExpression']) {
                $entry['expression'] = $expression;
            }

            if ($timezone !== null && $timezone !== '') {
                $entry['timezone'] = $timezone;
            }

            if ($entry === []) {
                unset($overrides[$id]);
            } else {
                $overrides[$id] = $entry;
            }
        }

        $this->settings->set(self::SETTING_OVERRIDES, (string) json_encode($overrides));
        $this->applyOverrides();
    }

    public function defaultTimezone(): string
    {
        $configured = $this->readSetting(self::SETTING_TIMEZONE);

        if (is_string($configured) && $configured !== '' && self::isValidTimezone($configured)) {
            return $configured;
        }

        if ($this->container->bound('config')) {
            /** @var ConfigRepository $config */
            $config = $this->container->make('config');
            $appTimezone = $config->get('app.timezone');

            if (is_string($appTimezone) && self::isValidTimezone($appTimezone)) {
                return $appTimezone;
            }
        }

        return 'UTC';
    }

    /**
     * @return array<string, array{expression?: string, timezone?: string}>
     */
    public function getOverrides(): array
    {
        $raw = $this->readSetting(self::SETTING_OVERRIDES);

        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function isValidTimezone(string $timezone): bool
    {
        if (self::$validTimezones === null) {
            self::$validTimezones = array_flip(DateTimeZone::listIdentifiers());
        }

        return isset(self::$validTimezones[$timezone]);
    }

    /**
     * @param array<int|string, mixed> $args
     */
    protected function uniqueTaskId(string $command, array $args, bool $disambiguate = false): string
    {
        $base = $command;

        if ($disambiguate && $args !== []) {
            $base .= ':'.substr(sha1((string) json_encode($args)), 0, 8);
        }

        $id = $base;
        $index = 2;

        while (isset($this->tasks[$id])) {
            $id = $base.'#'.$index;
            $index++;
        }

        return $id;
    }

    protected function timezoneName(DateTimeZone|string|null $timezone): ?string
    {
        if ($timezone instanceof DateTimeZone) {
            return $timezone->getName();
        }

        return is_string($timezone) && $timezone !== '' ? $timezone : null;
    }

    protected function nextRunAt(Event $event): ?string
    {
        try {
            return $event->nextRunDate('now', 0, false)->format(DateTimeInterface::ATOM);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{name: string, description: ?string}
     */
    protected function resolveCommandInfo(string $command, Event $event): array
    {
        $name = $command;
        $description = is_string($event->description) && $event->description !== '' ? $event->description : null;

        if (class_exists($command) && is_subclass_of($command, Command::class)) {
            $attributeName = null;
            $attributeDescription = null;

            $reflection = new ReflectionClass($command);
            $attributes = $reflection->getAttributes(AsCommand::class);

            if ($attributes !== []) {
                /** @var AsCommand $asCommand */
                $asCommand = $attributes[0]->newInstance();
                $attributeName = $asCommand->name;
                $attributeDescription = $asCommand->description !== '' ? $asCommand->description : null;
            }

            if ($attributeName !== null && ($description !== null || $attributeDescription !== null)) {
                return [
                    'name' => $attributeName,
                    'description' => $description ?? $attributeDescription,
                ];
            }

            try {
                $instance = $this->container->make($command);
                if ($instance instanceof Command) {
                    $name = $instance->getName() ?: ($attributeName ?? $command);
                    $description = $description ?? ($instance->getDescription() ?: $attributeDescription);
                }
            } catch (Throwable) {
                $name = $attributeName ?? $command;
                $description = $description ?? $attributeDescription;
            }
        }

        return [
            'name' => $name,
            'description' => $description,
        ];
    }

    /**
     * @param array<int|string, mixed> $args
     * @return string[]
     */
    protected function formatArgs(array $args): array
    {
        $formatted = [];

        foreach ($args as $key => $value) {
            if (is_int($key)) {
                $formatted[] = is_scalar($value) ? (string) $value : (string) json_encode($value);
            } elseif (is_bool($value)) {
                if ($value) {
                    $formatted[] = (string) $key;
                }
            } else {
                $formatted[] = $key.'='.(is_scalar($value) ? (string) $value : (string) json_encode($value));
            }
        }

        return $formatted;
    }

    protected function readSetting(string $key): ?string
    {
        try {
            $value = $this->settings->get($key);

            return is_string($value) ? $value : null;
        } catch (Throwable) {
            // Tests or early console boots without a migrated settings table fall back to defaults.
            return null;
        }
    }
}
