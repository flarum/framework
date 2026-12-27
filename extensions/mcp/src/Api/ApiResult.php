<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mcp\Api;

/**
 * A decoded JSON:API document returned by {@see ApiClient}.
 */
class ApiResult
{
    public const int MAX_STRING_LENGTH = 4000;
    public const int MAX_PAYLOAD_LENGTH = 100_000;

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $query the query the document was fetched with
     */
    public function __construct(
        protected array $document,
        protected array $query = [],
    ) {
    }

    /**
     * The raw document.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->document;
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return (array) ($this->document['meta'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    public function links(): array
    {
        return (array) ($this->document['links'] ?? []);
    }

    /**
     * Whether the primary data is a list of resources.
     */
    public function isList(): bool
    {
        $data = $this->document['data'] ?? null;

        return is_array($data) && array_is_list($data);
    }

    /**
     * The compact shape used in tool output: flat attributes, relationships as
     * identifiers, `*Html` attributes as plain text, long strings truncated and
     * the whole payload capped (lists are cut, with a `next` offset hint
     * unless the list can't be paged).
     *
     * With `$fullStrings`, the primary data's strings are kept whole, except
     * `*Html` copies of a source attribute, within the payload cap.
     *
     * @return array<string, mixed>
     */
    public function simplify(bool $paginated = true, bool $fullStrings = false): array
    {
        $data = $this->document['data'] ?? null;
        $limit = $fullStrings ? null : self::MAX_STRING_LENGTH;

        $payload = [
            'data' => match (true) {
                $this->isList() => array_map(fn (array $resource): array => static::simplifyResource($resource, $limit), $data),
                is_array($data) => static::simplifyResource($data, $limit),
                default => null,
            },
        ];

        $included = [];
        foreach ((array) ($this->document['included'] ?? []) as $resource) {
            if (is_array($resource) && isset($resource['type'], $resource['id'])) {
                $included[$resource['type'].':'.$resource['id']] ??= static::simplifyResource($resource);
            }
        }

        if ($included !== []) {
            $payload['included'] = array_values($included);
        }

        $meta = $this->meta();
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return static::fit($payload, $paginated ? (int) ($this->query['page']['offset'] ?? 0) : null);
    }

    /**
     * @param array<string, mixed> $resource
     * @return array<string, mixed>
     */
    public static function simplifyResource(array $resource, ?int $limit = self::MAX_STRING_LENGTH): array
    {
        $simple = [
            'type' => $resource['type'] ?? null,
            'id' => $resource['id'] ?? null,
        ];

        $simple += static::normaliseAttributes((array) ($resource['attributes'] ?? []), $limit);

        $relationships = [];
        foreach ((array) ($resource['relationships'] ?? []) as $name => $relationship) {
            if (! is_array($relationship) || ! array_key_exists('data', $relationship)) {
                continue;
            }

            $linkage = $relationship['data'];

            $relationships[$name] = match (true) {
                $linkage === null => null,
                is_array($linkage) && array_is_list($linkage) => array_map(
                    fn ($identifier): array => ['type' => $identifier['type'] ?? null, 'id' => $identifier['id'] ?? null],
                    $linkage
                ),
                is_array($linkage) => ['type' => $linkage['type'] ?? null, 'id' => $linkage['id'] ?? null],
                default => null,
            };
        }

        if ($relationships !== []) {
            $simple['relationships'] = $relationships;
        }

        return $simple;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public static function normaliseAttributes(array $attributes, ?int $limit = self::MAX_STRING_LENGTH): array
    {
        $truncate = fn (string $value): string => $limit === null ? $value : static::truncate($value, $limit);

        $normalised = [];

        foreach ($attributes as $name => $value) {
            if (is_string($value) && str_ends_with((string) $name, 'Html') && strlen((string) $name) > 4) {
                $plain = substr((string) $name, 0, -4);

                if (! array_key_exists($plain, $attributes)) {
                    $normalised[$plain] = $truncate(HtmlToText::convert($value));
                    continue;
                }

                // The source next to it is the text to work with; the rendering would only repeat it.
                $normalised[$name] = static::truncate($value);
                continue;
            }

            $normalised[$name] = is_string($value) ? $truncate($value) : $value;
        }

        return $normalised;
    }

    public static function truncate(string $value, int $limit = self::MAX_STRING_LENGTH): string
    {
        $length = mb_strlen($value);

        if ($length <= $limit) {
            return $value;
        }

        return mb_substr($value, 0, $limit).'… [truncated, '.($length - $limit).' more characters]';
    }

    /**
     * Cap a tool payload. A list under `$listKey` is cut from the end, and
     * `meta.truncated` plus `meta.next.offset` tell the model where to resume.
     * A null offset is a list that can't be resumed: it's cut without a hint.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function fit(array $payload, ?int $offset = 0, int $limit = self::MAX_PAYLOAD_LENGTH, string $listKey = 'data'): array
    {
        if (static::length($payload) <= $limit) {
            return $payload;
        }

        $data = $payload[$listKey] ?? null;

        if (is_array($data) && array_is_list($data)) {
            while ($data && static::length($payload) > $limit) {
                array_pop($data);
                $payload[$listKey] = $data;
                $payload = static::pruneIncluded($payload, $listKey);
            }

            $payload['meta'] = [
                ...(array) ($payload['meta'] ?? []),
                'truncated' => true,
                ...($offset === null ? [] : ['next' => ['offset' => $offset + count($data)]]),
            ];
        } else {
            $payload['meta'] = [...(array) ($payload['meta'] ?? []), 'truncated' => true];
        }

        if (static::length($payload) > $limit) {
            unset($payload['included']);
        }

        if (is_array($data) && ! array_is_list($data)) {
            $payload[$listKey] = static::cutLongestStrings($payload, $listKey, $limit);
        }

        return $payload;
    }

    /**
     * Gives up, leaving the payload as it is, when its attributes alone can't
     * make up the excess (a long relationship list).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected static function cutLongestStrings(array $payload, string $listKey, int $limit): array
    {
        $resource = (array) $payload[$listKey];

        $candidates = array_filter(
            $resource,
            fn ($value, $key): bool => is_string($value) && ! in_array($key, ['type', 'id'], true),
            ARRAY_FILTER_USE_BOTH
        );

        // Encoded lengths: escaping makes a string longer in the payload than as text.
        $encoded = array_map(
            fn (string $value): int => mb_strlen((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) - 2,
            $candidates
        );

        if (array_sum($encoded) < static::length($payload) - $limit) {
            return $resource;
        }

        arsort($encoded);

        foreach ($encoded as $key => $encodedLength) {
            $excess = static::length($payload) - $limit;

            if ($excess <= 0) {
                break;
            }

            $length = mb_strlen($resource[$key]);
            $cut = (int) ceil($excess * $length / max($encodedLength, 1));

            // 100 characters of room for the truncation marker, which would outgrow a short string.
            if ($length <= 100) {
                break;
            }

            $resource[$key] = static::truncate($resource[$key], max(0, $length - $cut - 100));
            $payload[$listKey] = $resource;
        }

        return $resource;
    }

    /**
     * Keep only the included resources something left in the payload refers to.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected static function pruneIncluded(array $payload, string $listKey = 'data'): array
    {
        if (empty($payload['included'])) {
            return $payload;
        }

        $referenced = [];
        $collect = function (array $resource) use (&$referenced): void {
            foreach ((array) ($resource['relationships'] ?? []) as $linkage) {
                foreach (is_array($linkage) && array_is_list($linkage) ? $linkage : [$linkage] as $identifier) {
                    if (is_array($identifier) && isset($identifier['type'], $identifier['id'])) {
                        $referenced[$identifier['type'].':'.$identifier['id']] = true;
                    }
                }
            }
        };

        foreach ((array) $payload[$listKey] as $resource) {
            $collect((array) $resource);
        }

        // One level of nesting covers the includes core tools request (post.user, discussion.user).
        foreach ($payload['included'] as $resource) {
            if (isset($referenced[$resource['type'].':'.$resource['id']])) {
                $collect($resource);
            }
        }

        $payload['included'] = array_values(array_filter(
            $payload['included'],
            fn (array $resource): bool => isset($referenced[$resource['type'].':'.$resource['id']])
        ));

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function length(array $payload): int
    {
        return mb_strlen((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
