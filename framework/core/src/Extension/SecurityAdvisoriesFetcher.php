<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extension;

use Composer\Semver\Semver;
use Flarum\Foundation\Application;
use Flarum\Group\Group;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\Job\SendInformationalEmailJob;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Queue\Queue;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * @phpstan-type Advisory array{id: string, package: string, title: string, link: string|null, severity: string|null, affectedVersions: string}
 */
class SecurityAdvisoriesFetcher
{
    public const SETTINGS_KEY = 'flarum-core.security_advisories';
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
    ) {
    }

    /**
     * @throws RuntimeException
     * @return list<Advisory>
     */
    public function sync(bool $notify = false): array
    {
        $versions = $this->installedVersions();

        try {
            $advisories = $this->affecting($versions, $this->fetch(array_keys($versions)));
        } catch (RuntimeException $e) {
            $this->logger->warning($e->getMessage());

            throw $e;
        }

        $this->settings->set(self::SETTINGS_KEY, json_encode($advisories));

        if ($notify && $this->settings->get(self::NOTIFY_ADMINS_SETTING)) {
            $notified = $this->stored(self::NOTIFIED_KEY);
            $new = array_values(array_filter($advisories, fn (array $advisory): bool => ! in_array($advisory['id'], $notified, true)));

            if ($new !== []) {
                $this->notifyAdmins($new);
            }

            $this->settings->set(self::NOTIFIED_KEY, json_encode(array_column($advisories, 'id')));
        }

        return $advisories;
    }

    /**
     * @return list<Advisory>
     */
    public function current(): array
    {
        $advisories = $this->stored(self::SETTINGS_KEY);

        // Compared again, so an advisory is gone as soon as its package is updated.
        return $advisories === [] ? [] : $this->affecting($this->installedVersions(), $advisories);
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
            // The names of packages from elsewhere may be private, so they aren't sent to Packagist.
            if (str_starts_with((string) $extension->composerJsonAttribute('notification-url'), 'https://packagist.org/')) {
                $versions[$extension->name] = $extension->getVersion();
            }
        }

        return $versions;
    }

    /**
     * @param string[] $packages
     * @throws RuntimeException
     * @return list<Advisory>
     */
    protected function fetch(array $packages): array
    {
        try {
            $response = $this->client->post(self::SOURCE_URL, [
                'allow_redirects' => false,
                'timeout' => 10,
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'Flarum/'.Application::VERSION,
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
            foreach ($entries as $entry) {
                if (! isset($entry['advisoryId'], $entry['title'], $entry['affectedVersions'])) {
                    continue;
                }

                $link = $entry['link'] ?? null;

                $advisories[] = [
                    'id' => $entry['advisoryId'],
                    'package' => $package,
                    'title' => $entry['title'],
                    'link' => is_string($link) && preg_match('#^https?://#i', $link) ? $link : null,
                    'severity' => $entry['severity'] ?? null,
                    'affectedVersions' => $entry['affectedVersions'],
                ];
            }
        }

        return $advisories;
    }

    /**
     * @param list<Advisory> $advisories
     */
    protected function notifyAdmins(array $advisories): void
    {
        $admins = User::whereHas('groups', function ($q): void {
            $q->where('id', Group::ADMINISTRATOR_ID);
        })->get();

        $defaultLocale = $this->settings->get('default_locale');
        $previousLocale = $this->translator->getLocale();

        $lines = array_map(
            fn (array $advisory): string => implode("\n", array_filter(["{$advisory['package']}: {$advisory['title']}", $advisory['link']])),
            $advisories
        );

        $notified = false;
        $failure = null;

        try {
            foreach ($admins as $admin) {
                $locale = $admin->getPreference('locale') ?? $defaultLocale;
                $this->translator->setLocale($locale);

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

                try {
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
    }

    protected function stored(string $key): array
    {
        $data = json_decode($this->settings->get($key) ?? '', true);

        return is_array($data) ? $data : [];
    }
}
