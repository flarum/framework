<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Discover;

use Flarum\ExtensionManager\Run\RunStarter;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\ClientInterface;

/**
 * Finds extensions on flarum.org, and on Packagist when flarum.org has no answer, no match or no such category.
 *
 * A subclass, so that an extension that replaces `Packagist` in the container still replaces the whole catalogue.
 */
class Catalogue extends Packagist
{
    public const FLARUM_ORG = 'flarum.org';
    public const PACKAGIST = 'packagist';

    /** @param array<string,array{q?:string,tags?:list<string>,type?:string}> $categories */
    public function __construct(
        TranslatorInterface $translator,
        Cache $cache,
        ClientInterface $http,
        AbandonedList $abandoned,
        protected FlarumOrg $flarumOrg,
        array $categories = self::CATEGORIES,
    ) {
        parent::__construct($translator, $cache, $http, $abandoned, $categories);
    }

    /**
     * `search()` stays Packagist's alone, so whoever pages through it gets one list.
     *
     * @param string $source where the first page came from, needed for a later one from flarum.org: the two order their results
     *     differently, so a later page from the other one would repeat some extensions and miss others
     * @return array{results:list<array<string,mixed>>, total:int, error:?string, more:bool, page:int, source:string}
     */
    public function searchFrom(string $source, string $query, int $perPage = 12, int $page = 1, string $category = ''): array
    {
        $first = $page === 1 && $source === '';

        if (($first || $source === self::FLARUM_ORG) && $perPage === FlarumOrg::PER_PAGE && $this->onFlarumOrg($category)) {
            $found = $this->flarumOrg->search($query, $page, $category);
            $results = $this->flagAbandoned($found['results'] ?? [], trim($query) === '');

            if ($found !== null && (! $first || $this->answers($query, $results))) {
                return [
                    'results' => $results,
                    'total' => $found['total'],
                    'error' => null,
                    'more' => $found['more'] && $page < self::LAST_PAGE,
                    'page' => $page,
                    'source' => self::FLARUM_ORG,
                ];
            }

            if (! $first) {
                return [
                    'results' => [],
                    'total' => 0,
                    'error' => $this->translator->trans('flarum-extension-manager.api.discover.next_page_unavailable'),
                    'more' => true,
                    'page' => $page,
                    'source' => self::FLARUM_ORG,
                ];
            }
        }

        return $this->search($query, $perPage, $page, $category) + ['source' => self::PACKAGIST];
    }

    /**
     * A package asked for by its name can be too new for flarum.org, which then finds only what resembles it.
     *
     * @param list<array<string,mixed>> $results
     */
    protected function answers(string $query, array $results): bool
    {
        $name = strtolower(trim($query));

        return $results !== [] && (! RunStarter::isPackageName($name)
            || array_filter(array_column($results, 'name'), fn (string $found) => str_starts_with($found, $name)) !== []);
    }

    /** Not when an extension gave the category another meaning. */
    protected function onFlarumOrg(string $category): bool
    {
        return in_array($category, ['', ...FlarumOrg::CATEGORIES], true)
            && ($this->categories[$category] ?? null) === (self::CATEGORIES[$category] ?? null);
    }
}
