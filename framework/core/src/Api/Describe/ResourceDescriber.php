<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Describe;

use BackedEnum;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Http\RequestUtil;
use Flarum\Search\SearchManager;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use Tobyz\JsonApiServer\Resource\Resource;

/**
 * Describes a JSON:API resource to a client, as far as the given actor may use it.
 *
 * @phpstan-import-type FieldDescription from FieldDescriber
 * @phpstan-type FilterDescription array{
 *     key: string,
 *     kind: 'string'|'boolean'|'enum'|'relationship'|'date'|'number',
 *     label: string,
 *     schema?: array<string, mixed>,
 *     enum?: list<string>,
 *     enumLabels?: array<string, string>,
 *     related?: string,
 *     multiple?: bool,
 *     range?: bool,
 *     required?: bool,
 *     default?: string,
 *     negatable?: bool
 * }
 * @phpstan-type Descriptor array{
 *     schemaVersion: int,
 *     endpoint: string,
 *     label: array{one: string, other: string},
 *     capabilities: array{list: bool, create: bool, delete?: true},
 *     rowAbilities?: array<string, string>,
 *     pagination?: array{defaultLimit: int, maxLimit: int},
 *     defaultSort?: string,
 *     search?: true,
 *     sorts?: list<string>,
 *     filters?: list<FilterDescription>,
 *     fields: list<FieldDescription>
 * }
 */
class ResourceDescriber
{
    public const int SCHEMA_VERSION = 1;

    /** `ResourceSchemaResource` makes its fields from this list, so a key missing here is never sent. */
    public const array KEYS = [
        'schemaVersion',
        'endpoint',
        'label',
        'capabilities',
        'rowAbilities',
        'pagination',
        'defaultSort',
        'search',
        'sorts',
        'filters',
        'fields',
    ];

    public function __construct(
        protected JsonApi $api,
        protected SearchManager $search,
        protected FieldDescriber $fields,
        protected Container $container
    ) {
    }

    /**
     * @phpstan-assert-if-true AbstractDatabaseResource $resource
     */
    public function isDescribable(Resource $resource): bool
    {
        if (! $resource instanceof AbstractDatabaseResource) {
            return false;
        }

        foreach ($this->container->make('flarum.api.describable_resources') as $class) {
            if ($resource instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public function canDescribe(Resource $resource, User $actor, ServerRequestInterface $request): bool
    {
        if (! $this->isDescribable($resource)) {
            return false;
        }

        $request = $this->standInRequest($request, $actor);
        $endpoints = $this->endpoints($resource);

        return $this->canList($resource, $request, $endpoints['index'] ?? null)
            || $this->canCreate($resource, $request, $endpoints['create'] ?? null);
    }

    /**
     * @return Descriptor
     */
    public function describe(Resource $resource, User $actor, ServerRequestInterface $request): array
    {
        if (! $this->isDescribable($resource)) {
            throw new InvalidArgumentException("The resource [{$resource->type()}] is not describable.");
        }

        $request = $this->standInRequest($request, $actor);

        $endpoints = $this->endpoints($resource);

        $contexts = $this->contexts($resource, $request, $endpoints);

        $sorts = $this->visibleSorts($resource, $contexts['index']);
        $sortable = array_fill_keys($sorts, true);

        $canCreate = $this->canCreate($resource, $request, $endpoints['create'] ?? null);

        // Fields like `UserResource::email` are writable whenever `creating()`. If `create`
        // were described to actors who can't create, all who can list users would get their rules.
        $update = $endpoints['update'] ?? null;
        $writeModes = array_keys(array_filter(['create' => $canCreate, 'update' => $update !== null]));

        $fields = $this->describeFields($resource, $contexts, $sortable, $writeModes);
        $rowAbilities = $this->rowAbilities($resource, $fields);

        // An actor whom the Update endpoint refuses gets no update rules, unless there is
        // `rowAbilities.edit`: a real row may pass a policy that the blank model fails.
        if ($update && ! isset($rowAbilities['edit']) && ! $this->allowed($update, $contexts['update'])) {
            $fields = $this->describeFields($resource, $contexts, $sortable, array_values(array_diff($writeModes, ['update'])));
        }

        $index = $endpoints['index'] ?? null;

        $descriptor = [
            'schemaVersion' => self::SCHEMA_VERSION,
            'endpoint' => '/'.$resource->type(),
            'label' => $this->label($resource->type()),
            'capabilities' => [
                'list' => $this->canList($resource, $request, $index),
                'create' => $canCreate,
            ],
        ];

        if ($this->canDelete($request, $endpoints['delete'] ?? null, $contexts['update'])) {
            $descriptor['capabilities']['delete'] = true;
        }

        if ($rowAbilities) {
            $descriptor['rowAbilities'] = $rowAbilities;
        }

        if ($index instanceof Endpoint\Index) {
            if ($index->limit !== null) {
                $descriptor['pagination'] = ['defaultLimit' => $index->limit, 'maxLimit' => $index->maxLimit];
            }

            if ($index->defaultSort !== null) {
                $descriptor['defaultSort'] = $index->defaultSort;
            }
        }

        $search = $this->search->describeSearch($resource->model(), $actor);

        if ($search['fulltext']) {
            $descriptor['search'] = true;
        }

        if ($sorts) {
            $descriptor['sorts'] = $sorts;
        }

        if ($filters = $this->filters($resource->type(), $search['filters'], $fields)) {
            $descriptor['filters'] = $filters;
        }

        $descriptor['fields'] = $fields;

        return $descriptor;
    }

    /**
     * @param array{create: DescribeContext, update: DescribeContext, show: DescribeContext, index: DescribeContext} $contexts
     * @param array<string, true> $sortable
     * @param list<'create'|'update'> $writeModes
     *
     * @return list<FieldDescription>
     */
    protected function describeFields(AbstractDatabaseResource $resource, array $contexts, array $sortable, array $writeModes): array
    {
        $fields = [];
        $serverDecided = ['create' => [], 'update' => []];

        foreach ($resource->resolveFields() as $field) {
            try {
                $description = $this->fields->describe($field, $resource, $contexts, $sortable, $writeModes);
            } catch (Throwable $e) {
                $this->fields->report($e, $field, $resource->type());
                $description = null;
            }

            if ($description !== null) {
                $fields[] = $description;
            }

            // The create form starts from a published default, unless the field has no input or can be hidden.
            $inForm = isset($description['default'])
                && ($description['ui']['widget'] ?? null) !== 'hidden'
                && ! isset($description['ui']['visibleWhen']);

            if (! $inForm && $this->fields->createFillsIn($field) !== false) {
                $serverDecided['create'][] = $field->name;
            }

            if ($this->fields->changesBeforeValidation($field, $resource)) {
                // Only a value that is sent, or that create fills in, is deserialized.
                foreach (array_keys(($description['writable'] ?? []) + ($field->default ? ['create' => true] : [])) as $mode) {
                    $serverDecided[$mode][] = $field->name;
                }
            }
        }

        return array_map(fn (array $description) => $this->leaveConditionsToServer($description, $serverDecided), $fields);
    }

    /**
     * Create fills in defaults, and both modes deserialize, before validating, so the client
     * can't judge a condition on a field whose final value it doesn't have.
     *
     * @param FieldDescription $description
     * @param array{create: list<string>, update: list<string>} $serverDecided field names by write mode
     *
     * @return FieldDescription
     */
    protected function leaveConditionsToServer(array $description, array $serverDecided): array
    {
        foreach ($description['requiredWhen'] ?? [] as $mode => $conditions) {
            $kept = array_values(array_filter($conditions, fn (array $condition) => ! array_intersect($condition['fields'], $serverDecided[$mode])));

            if ($kept === $conditions) {
                continue;
            }

            $description['requiredConditional'] = true;

            if ($kept) {
                $description['requiredWhen'][$mode] = $kept;
            } else {
                unset($description['requiredWhen'][$mode]);
            }
        }

        if (empty($description['requiredWhen'])) {
            unset($description['requiredWhen']);
        }

        return $description;
    }

    /**
     * @return array{index?: Endpoint\Index, create?: Endpoint\Create, update?: Endpoint\Update, show?: Endpoint\Show, delete?: Endpoint\Delete}
     */
    protected function endpoints(AbstractDatabaseResource $resource): array
    {
        $found = [];

        foreach ($resource->resolveEndpoints() as $endpoint) {
            $key = match (true) {
                $endpoint instanceof Endpoint\Index => 'index',
                $endpoint instanceof Endpoint\Create => 'create',
                $endpoint instanceof Endpoint\Update => 'update',
                $endpoint instanceof Endpoint\Show => 'show',
                $endpoint instanceof Endpoint\Delete => 'delete',
                default => null,
            };

            if ($key && ! isset($found[$key])) {
                $found[$key] = $endpoint;
            }
        }

        return $found;
    }

    /**
     * @return array{create: DescribeContext, update: DescribeContext, show: DescribeContext, index: DescribeContext}
     */
    protected function contexts(AbstractDatabaseResource $resource, ServerRequestInterface $request, array $endpoints): array
    {
        $base = $this->baseContext($resource, $request);

        // For a guest, `UserResource::newModel()` would set the locale preference from a cookie.
        $isGuest = RequestUtil::getActor($request)->isGuest();

        $contexts = [];

        foreach (['create', 'update', 'show', 'index'] as $mode) {
            $context = $base->withMode($mode);

            if (isset($endpoints[$mode])) {
                $context = $context->withEndpoint($endpoints[$mode]);
            }

            if ($mode !== 'index') {
                $model = $isGuest ? new ($resource->model()) : $resource->newModel($context);

                if ($mode !== 'create') {
                    $model->exists = true;
                }

                $context = $context->withModel($model);
            }

            $contexts[$mode] = $context;
        }

        return $contexts;
    }

    /**
     * The request without its query, body and route parameters, which are meant for `resource-schemas`.
     */
    protected function standInRequest(ServerRequestInterface $request, User $actor): ServerRequestInterface
    {
        $request = $request
            ->withQueryParams([])
            ->withParsedBody(null)
            ->withoutAttribute('routeParameters');

        return RequestUtil::withActor($request, $actor);
    }

    protected function baseContext(AbstractDatabaseResource $resource, ServerRequestInterface $request): DescribeContext
    {
        return (new DescribeContext($this->api, $request))
            ->withCollection($resource)
            ->withResource($resource);
    }

    protected function canList(AbstractDatabaseResource $resource, ServerRequestInterface $request, ?Endpoint\Index $endpoint): bool
    {
        if (! $endpoint) {
            return false;
        }

        return $this->allowed($endpoint, $this->baseContext($resource, $request)->withMode('index')->withEndpoint($endpoint));
    }

    /**
     * Checked without a model, so only global permissions count.
     */
    protected function canCreate(AbstractDatabaseResource $resource, ServerRequestInterface $request, ?Endpoint\Create $endpoint): bool
    {
        if (! $endpoint) {
            return false;
        }

        return $this->allowed($endpoint, $this->baseContext($resource, $request)->withMode('create')->withEndpoint($endpoint));
    }

    /**
     * Checked against a blank model, which a policy that decides per record may
     * deny. The row's own `canDelete` says whether that row can be deleted.
     */
    protected function canDelete(ServerRequestInterface $request, ?Endpoint\Delete $endpoint, DescribeContext $update): bool
    {
        if (! $endpoint || RequestUtil::getActor($request)->isGuest()) {
            return false;
        }

        return $this->allowed($endpoint, $update->withEndpoint($endpoint));
    }

    protected function allowed(Endpoint\Endpoint $endpoint, Context $context): bool
    {
        try {
            return $endpoint->isVisible($context);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    protected function visibleSorts(AbstractDatabaseResource $resource, Context $context): array
    {
        $names = [];

        foreach ($resource->resolveSorts() as $sort) {
            try {
                if ($sort->isVisible($context)) {
                    $names[] = $sort->name;
                }
            } catch (Throwable) {
                // Fail closed.
            }
        }

        return $names;
    }

    /**
     * @return array{one: string, other: string}
     */
    protected function label(string $type): array
    {
        $humanised = ucfirst(str_replace(['-', '_'], ' ', $type));

        return [
            'one' => $this->fields->translate("core.admin.resource.$type.label_one") ?? Str::singular($humanised),
            'other' => $this->fields->translate("core.admin.resource.$type.label_other") ?? $humanised,
        ];
    }

    /**
     * @param list<FieldDescription> $fields
     *
     * @return array<string, string>
     */
    protected function rowAbilities(AbstractDatabaseResource $resource, array $fields): array
    {
        $visible = [];

        foreach ($fields as $field) {
            if (($field['visible'] ?? true) && ! isset($field['relationship'])) {
                $visible[$field['name']] = true;
            }
        }

        $abilities = array_filter(
            ['edit' => 'canEdit', 'delete' => 'canDelete'],
            fn (string $attribute) => isset($visible[$attribute])
        );

        $overrides = $this->container->make('flarum.api.resource_row_abilities');

        foreach ($overrides as $class => $override) {
            if ($resource instanceof $class) {
                $abilities = array_merge($abilities, $override);
            }
        }

        // An attribute the actor cannot see would hide the action on every row.
        return array_filter($abilities, fn ($attribute) => is_string($attribute) && isset($visible[$attribute]));
    }

    /**
     * @param array<string, array<string, mixed>> $descriptions by filter key, only those the actor may see
     * @param list<FieldDescription> $fields
     *
     * @return list<FilterDescription>
     */
    protected function filters(string $type, array $descriptions, array $fields): array
    {
        $fieldsByName = array_column($fields, null, 'name');
        $described = [];

        foreach ($descriptions as $key => $description) {
            $key = (string) $key;
            $field = $fieldsByName[$key] ?? null;
            $snake = Str::snake($key);

            $label = $description['label'] ?? null;
            $description['label'] = is_string($label) && $label !== ''
                ? ($this->fields->translate($label) ?? $label)
                : ($field['label']
                    ?? $this->fields->translate("core.admin.resource.$type.filters.$snake")
                    ?? ucfirst(str_replace('_', ' ', $snake)));

            if (! empty($description['enum'])) {
                $asString = fn (mixed $value) => (string) ($value instanceof BackedEnum ? $value->value : $value);
                $enum = $description['enum'] = array_values(array_map($asString, $description['enum']));

                if (isset($description['default'])) {
                    $description['default'] = $asString($description['default']);
                }

                $labels = [];

                foreach ((array) ($description['enumLabels'] ?? []) as $value => $enumLabel) {
                    if (is_string($enumLabel)) {
                        $labels[(string) $value] = $this->fields->translate($enumLabel) ?? $enumLabel;
                    }
                }

                $labels += $this->fields->enumLabels($type, $key, $enum, 'filters.')
                    + array_intersect_key($field['enumLabels'] ?? [], array_flip($enum));

                if ($labels) {
                    $description['enumLabels'] = $labels;
                } else {
                    unset($description['enumLabels']);
                }
            }

            $described[] = ['key' => $key] + $description;
        }

        return $described;
    }
}
