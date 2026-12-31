<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Discover;

use Flarum\ExtensionManager\Run\RunStarter;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * flarum.org's extension catalogue: names, icons and authors, which Packagist doesn't have.
 *
 * It only ever describes extensions. Whether one can be installed is worked out from Packagist's metadata.
 */
class FlarumOrg
{
    public const URL = 'https://flarum.org/api/public/v1/extensions';

    /** The API's page size, which can't be changed. */
    public const PER_PAGE = 12;

    public const CATEGORIES = ['theme', 'language', 'widget'];

    protected const DOWN = 'down';

    /** A style, an icon and which way it faces: Font Awesome's other classes can resize an icon or move it out of its box. */
    protected const ICON = '/^(fa[srb]|fa-(solid|regular|brands)) fa(-[a-z0-9]+)+( fa-(rotate-(90|180|270)|flip-(horizontal|vertical|both)))*$/D';

    /**
     * @param Cache $cache its expiry is how long a page is kept, and how long the API is left alone after failing
     * @param int $major the Flarum major this forum runs
     */
    public function __construct(
        protected Cache $cache,
        protected ClientInterface $http,
        protected int $major,
    ) {
    }

    /**
     * @return array{results:list<array<string,mixed>>, total:int, more:bool}|null null when there is no usable answer
     */
    public function search(string $query, int $page = 1, string $category = ''): ?array
    {
        $query = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', mb_scrub($query))));

        // In a fixed order and without defaults, so that every forum asks for the same address and caches can answer.
        $url = self::URL.'?'.http_build_query(array_filter([
            'category' => $category,
            'flarum' => $this->major,
            'page' => $page > 1 ? $page : '',
            'q' => $query,
        ], fn (int|string $value): bool => $value !== ''), '', '&', PHP_QUERY_RFC3986);

        // Searches aren't kept: there is no end to what can be typed.
        $cached = $query === '' ? $this->cache->get($url) : null;

        if ($cached !== null) {
            /** @var array{results:list<array<string,mixed>>, total:int, more:bool} $cached */
            return $cached;
        }

        // Packagist can't take over a later page, so that is always worth asking for.
        if ($page === 1 && $this->cache->get(self::DOWN) !== null) {
            return null;
        }

        $found = $this->fetch($url);

        if ($found !== null && $query === '') {
            $this->cache->put($url, $found);
        }

        return $found;
    }

    /** @return array{results:list<array<string,mixed>>, total:int, more:bool}|null */
    protected function fetch(string $url): ?array
    {
        $status = 0;
        $body = null;

        try {
            $response = $this->http->request('GET', $url, [
                'connect_timeout' => 2,
                'timeout' => 4,
                'http_errors' => false,
                'allow_redirects' => false,
                'headers' => ['Accept' => 'application/json', 'User-Agent' => Packagist::USER_AGENT],
            ]);
            $status = $response->getStatusCode();
            $body = $status === 200 ? json_decode((string) $response->getBody(), true) : null;
        } catch (GuzzleException) {
        }

        if (! is_array($body) || ! is_array($body['data'] ?? null) || ! is_array($body['meta'] ?? null)) {
            // 422 is about this search, not about the API.
            if ($status !== 422) {
                $this->cache->put(self::DOWN, ['status' => $status]);
            }

            return null;
        }

        $results = array_values(array_filter(array_map($this->extension(...), $body['data'])));

        return [
            'results' => $results,
            'total' => is_int($body['meta']['total'] ?? null) ? $body['meta']['total'] : count($results),
            'more' => ($body['meta']['has_more'] ?? null) === true,
        ];
    }

    /**
     * Much of this was written by whoever published the extension, so only what has the expected shape is kept.
     *
     * @return array<string,mixed>|null
     */
    protected function extension(mixed $row): ?array
    {
        $name = is_array($row) ? $this->text($row['package'] ?? null) : '';

        if (! RunStarter::isPackageName($name)) {
            return null;
        }

        $replacement = $this->text($row['replacement_package'] ?? null);
        $author = is_array($row['author'] ?? null) ? $row['author'] : [];
        $authorName = $this->text($author['name'] ?? null);

        return [
            'name' => $name,
            'title' => $this->text($row['name'] ?? null) ?: null,
            'description' => $this->text($row['description'] ?? null),
            'downloads' => is_int($row['downloads'] ?? null) ? $row['downloads'] : 0,
            'abandoned' => ($row['abandoned'] ?? null) === true ? (RunStarter::isPackageName($replacement) ? $replacement : true) : false,
            'url' => $this->address($row['url'] ?? null, 'flarum.org'),
            'supportUrl' => $this->address($row['support_url'] ?? null, 'discuss.flarum.org'),
            'releasedAt' => $this->date($row['released_at'] ?? null),
            'author' => $authorName === '' ? null : [
                'name' => $authorName,
                'url' => $this->address($author['url'] ?? null, 'flarum.org'),
                'verified' => ($author['verified'] ?? null) === true,
            ],
            'icon' => is_array($row['icon'] ?? null) ? $this->icon($row['icon']) : null,
        ];
    }

    /**
     * @param array<mixed> $icon
     * @return array{name:?string, image:?string, color:?string, backgroundColor:?string}|null
     */
    protected function icon(array $icon): ?array
    {
        $class = $this->text($icon['class'] ?? null);
        $name = preg_match(self::ICON, $class) ? $class : null;
        $image = $this->address($icon['url'] ?? null, 'flarum.org');

        if ($name === null && $image === null) {
            return null;
        }

        return [
            'name' => $name,
            'image' => $image,
            'color' => $this->colour($icon['color'] ?? null),
            'backgroundColor' => $this->colour($icon['background_color'] ?? null),
        ];
    }

    protected function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    protected function colour(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9a-f]{6}$/iD', $value) ? $value : null;
    }

    protected function date(mixed $value): ?string
    {
        $time = is_string($value) ? strtotime($value) : false;

        return $time === false ? null : gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    protected function address(mixed $value, string $host): ?string
    {
        return is_string($value) && str_starts_with($value, "https://$host/") && filter_var($value, FILTER_VALIDATE_URL) !== false ? $value : null;
    }
}
