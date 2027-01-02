<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extension;

use Carbon\Carbon;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Flarum\Foundation\Application;
use Flarum\Group\Group;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\DriverInterface;
use Flarum\Mail\Job\SendInformationalEmailJob;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Queue;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * @phpstan-type Advisory array{id: string, package: string, title: string, link: string|null, severity: string|null, affectedVersions: string}
 * @phpstan-type Status array{checkedAt: string|null, advisories: list<Advisory>, unchecked: list<string>}
 */
class SecurityAdvisoriesFetcher
{
    public const SETTINGS_KEY = 'flarum-core.security_advisories';
    public const CHECK_DAILY_SETTING = 'flarum-core.check_security_advisories_daily';
    public const NOTIFY_ADMINS_SETTING = 'flarum-core.notify_admins_on_security_advisories';
    public const NOTIFIED_KEY = 'flarum-core.security_advisories_notified';

    protected const SOURCE_URL = 'https://packagist.org/api/security-advisories/';
    protected const CORE_PACKAGE = 'flarum/core';
    protected const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    public function __construct(
        protected ExtensionManager $extensions,
        protected SettingsRepositoryInterface $settings,
        protected Client $client,
        protected Queue $queue,
        protected TranslatorInterface $translator,
        protected LoggerInterface $logger,
        protected Container $container,
    ) {
    }

    /**
     * @throws RuntimeException
     * @return Status
     */
    public function sync(bool $notify = false): array
    {
        $versions = $this->installedVersions();

        try {
            $fetched = $this->fetch(array_keys($versions));
        } catch (RuntimeException $e) {
            $this->logger->warning($e->getMessage());

            throw $e;
        }

        $advisories = $this->affecting($versions, array_merge(...array_values($fetched)));

        $this->settings->set(self::SETTINGS_KEY, json_encode([
            'checkedAt' => Carbon::now()->toIso8601String(),
            'packages' => array_intersect_key($versions, $fetched),
            'advisories' => $advisories,
        ]));

        if ($notify && $this->settings->get(self::NOTIFY_ADMINS_SETTING)) {
            $notified = $this->stored(self::NOTIFIED_KEY);
            $new = array_values(array_filter($advisories, fn (array $advisory): bool => ! in_array($advisory['id'], $notified, true)));

            // The driver isn't injected, as one that throws would take the admin panel down with it.
            if ($new === [] || ($this->container->make(DriverInterface::class)->canSend() && $this->notifyAdmins($new))) {
                $this->settings->set(self::NOTIFIED_KEY, json_encode(array_column($advisories, 'id')));
            }
        }

        return $this->status();
    }

    /**
     * @return Status
     */
    public function status(): array
    {
        $stored = $this->stored(self::SETTINGS_KEY);

        if ($stored === []) {
            return ['checkedAt' => null, 'advisories' => [], 'unchecked' => []];
        }

        $versions = $this->installedVersions();
        $installed = [self::CORE_PACKAGE, ...$this->extensions->getExtensions()->map(fn (Extension $extension): string => $extension->name)->values()];

        return [
            'checkedAt' => $stored['checkedAt'],
            // Compared again, so an advisory is gone as soon as its package is updated.
            'advisories' => $this->affecting($versions, $stored['advisories']),
            'unchecked' => array_values(array_diff($installed, array_keys(array_intersect_assoc($stored['packages'], $versions)))),
        ];
    }

    /**
     * @param array<string, string> $versions
     * @param Advisory[] $advisories
     * @return list<Advisory>
     */
    protected function affecting(array $versions, array $advisories): array
    {
        $advisories = array_filter(
            $advisories,
            fn (array $advisory): bool => isset($versions[$advisory['package']])
                && $this->isAffected($versions[$advisory['package']], $advisory['affectedVersions'])
        );

        usort($advisories, fn (array $a, array $b): int => $this->rank($a['severity']) <=> $this->rank($b['severity']));

        return $advisories;
    }

    protected function isAffected(string $version, string $affectedVersions): bool
    {
        try {
            return Semver::satisfies($version, $affectedVersions);
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    protected function rank(?string $severity): int
    {
        $rank = array_search($severity, self::SEVERITIES, true);

        return $rank === false ? count(self::SEVERITIES) : $rank;
    }

    /**
     * @return array<string, string>
     */
    protected function installedVersions(): array
    {
        $versions = [self::CORE_PACKAGE => Application::VERSION];

        foreach ($this->extensions->getExtensions() as $extension) {
            $version = (string) $extension->getVersion();

            // The names of packages from elsewhere may be private, so they aren't sent to Packagist.
            // A development version doesn't tell whether it has a fix.
            if (
                str_starts_with((string) $extension->composerJsonAttribute('notification-url'), 'https://packagist.org/')
                && VersionParser::parseStability($version) !== 'dev'
            ) {
                $versions[$extension->name] = $version;
            }
        }

        return $versions;
    }

    /**
     * @param string[] $packages
     * @throws RuntimeException
     * @return array<string, list<Advisory>> By package, without those Packagist doesn't know.
     */
    protected function fetch(array $packages): array
    {
        try {
            $response = $this->client->post(self::SOURCE_URL, [
                'allow_redirects' => false,
                'timeout' => 10,
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'Flarum',
                ],
                'form_params' => ['packages' => $packages],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Could not fetch security advisories: '.$e->getMessage(), 0, $e);
        }

        $data = json_decode((string) $response->getBody(), true);

        if (! is_array($data) || ! is_array($data['advisories'] ?? null)) {
            throw new RuntimeException('Security advisories returned invalid JSON.');
        }

        $advisories = [];

        foreach ($data['advisories'] as $package => $entries) {
            if (! is_array($entries)) {
                continue;
            }

            $advisories[$package] = [];

            foreach ($entries as $entry) {
                $link = $entry['link'] ?? null;
                $severity = $entry['severity'] ?? null;

                if (! is_string($entry['advisoryId'] ?? null) || ! is_string($entry['title'] ?? null) || ! is_string($entry['affectedVersions'] ?? null)) {
                    continue;
                }

                $advisories[$package][] = [
                    'id' => $entry['advisoryId'],
                    'package' => $package,
                    'title' => $entry['title'],
                    'link' => is_string($link) && preg_match('#^https?://#i', $link) ? $link : null,
                    'severity' => in_array($severity, self::SEVERITIES, true) ? $severity : null,
                    'affectedVersions' => $entry['affectedVersions'],
                ];
            }
        }

        return $advisories;
    }

    /**
     * @param list<Advisory> $advisories
     * @return bool Whether any admin was notified.
     */
    protected function notifyAdmins(array $advisories): bool
    {
        $admins = User::whereHas('groups', function ($q): void {
            $q->where('id', Group::ADMINISTRATOR_ID);
        })->where('is_email_confirmed', true)->get();

        $defaultLocale = $this->settings->get('default_locale');
        $previousLocale = $this->translator->getLocale();

        $notified = false;
        $failure = null;

        try {
            foreach ($admins as $admin) {
                try {
                    $locale = $admin->getPreference('locale') ?? $defaultLocale;
                    $this->translator->setLocale($locale);

                    $lines = array_map(fn (array $advisory): string => implode("\n", array_filter([
                        $this->translator->trans('core.email.security_advisories.line', ['package' => $advisory['package'], 'title' => $advisory['title']]),
                        $advisory['link'],
                    ])), $advisories);

                    $job = new SendInformationalEmailJob(
                        email: $admin->email,
                        displayName: $admin->display_name,
                        subject: $this->translator->trans('core.email.security_advisories.subject'),
                        body: implode("\n\n", [
                            $this->translator->trans('core.email.security_advisories.body_intro'),
                            ...$lines,
                            $this->translator->trans('core.email.security_advisories.body_outro'),
                        ]),
                        forumTitle: $this->settings->get('forum_title', ''),
                        locale: $locale,
                    );

                    $this->queue->push($job);
                    $notified = true;
                } catch (Throwable $e) {
                    $this->logger->error("Could not notify admin {$admin->id} about security advisories: {$e->getMessage()}");
                    $failure = $e;
                }
            }
        } finally {
            $this->translator->setLocale($previousLocale);
        }

        // Tried again on the next sync, unless that would email the others every day.
        if ($failure && ! $notified) {
            throw $failure;
        }

        return $notified;
    }

    protected function stored(string $key): array
    {
        $data = json_decode($this->settings->get($key) ?? '', true);

        return is_array($data) ? $data : [];
    }
}
