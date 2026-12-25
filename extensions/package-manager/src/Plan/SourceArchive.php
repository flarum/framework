<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Plan;

/**
 * Where a package with only a git source in the lock can be downloaded as a zip.
 *
 * Packagist builds a dist archive only for packages on GitHub, GitLab and
 * Bitbucket. A package on a Forgejo, Gitea, Codeberg or self-hosted GitLab has
 * only `source` in the lock, and Composer installs it with git, which a shared
 * host often cannot run. Those forges all serve an archive of any commit over
 * plain HTTPS, so no git is needed:
 *
 *   Forgejo, Gitea, Codeberg (and GitHub):  <repo>/archive/<commit>.zip
 *   GitLab:                                 <repo>/-/archive/<commit>/<name>-<commit>.zip
 *
 * These are only guesses: the plan phase asks each in turn and keeps the first
 * one that answers with a zip (see Fetcher::archiveFor()).
 */
final class SourceArchive
{
    /**
     * @param array<string,mixed> $source the lock's `source` block
     * @return list<string> addresses to try, in order; none for a source this cannot vouch for
     */
    public static function candidates(array $source): array
    {
        $commit = self::commit($source);
        $parts = parse_url((string) ($source['url'] ?? ''));

        if ($commit === null || strtolower((string) ($source['type'] ?? '')) !== 'git' || ! is_array($parts)) {
            return [];
        }

        // HTTPS only, as for every download. The address is rebuilt from the
        // host and path alone, so a user:token@ in the source never travels:
        // a credential comes from auth.json, for this host only.
        if (strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['query']) || isset($parts['fragment'])) {
            return [];
        }

        $segments = explode('/', (string) preg_replace('#\.git$#i', '', trim($parts['path'] ?? '', '/')));

        if (count($segments) < 2) {
            return [];
        }

        foreach ($segments as $segment) {
            if (! preg_match('/^[A-Za-z0-9._~-]+$/', $segment) || $segment === '.' || $segment === '..') {
                return [];
            }
        }

        $repo = 'https://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '').'/'.implode('/', $segments);
        $name = end($segments);

        return [
            "$repo/archive/$commit.zip",
            "$repo/-/archive/$commit/$name-$commit.zip",
        ];
    }

    /**
     * The full commit the lock names. Never a tag or a branch: those point
     * somewhere else tomorrow, and an archive of one would not be what the
     * lock says is installed.
     *
     * @param array<string,mixed> $source
     */
    public static function commit(array $source): ?string
    {
        $ref = strtolower((string) ($source['reference'] ?? ''));

        return preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $ref) ? $ref : null;
    }
}
