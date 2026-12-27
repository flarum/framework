<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Endpoint\Concerns;

use Flarum\Api\Context;
use Flarum\Api\Precognition;
use Flarum\Api\Resource\AbstractResource;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Tobyz\JsonApiServer\Exception\ForbiddenException;
use Tobyz\JsonApiServer\Exception\MethodNotAllowedException;

/**
 * A `204` means that the endpoint is visible to the actor, its `before()` hooks
 * let the request through and the fields pass their validation rules, not that
 * the write would succeed: authorization in `after()` hooks, resource hooks,
 * field setters and `Saving` listeners is skipped.
 */
trait HandlesPrecognition
{
    protected bool $precognitive = false;

    /**
     * Answer precognitive requests to this endpoint. Only switch this on when
     * its `before()` hooks and validation rules can run without a save following
     * them.
     */
    public function precognitive(bool $precognitive = true): static
    {
        $this->precognitive = $precognitive;

        return $this;
    }

    public function isPrecognitive(): bool
    {
        return $this->precognitive;
    }

    /**
     * Do what the action does up to and including validation, `before()` hooks
     * included. Must not have side effects.
     */
    abstract protected function validatePrecognitive(Context $context): void;

    /**
     * @param Context $context
     */
    public function handle(\Tobyz\JsonApiServer\Context $context): ?Response
    {
        if (! Precognition::active($context->request)) {
            return parent::handle($context);
        }

        if (strtolower($context->method()) !== strtolower($this->method)) {
            throw new MethodNotAllowedException();
        }

        /** @var AbstractResource $collection */
        $collection = $context->collection;

        $context = $context->withModelId($collection->id($context));

        if ($context->modelId !== null && $context->modelId !== '') {
            $context = $context->withModel($this->findResource($context, $context->modelId));
        }

        if (! $this->isVisible($context)) {
            throw new ForbiddenException();
        }

        $this->validatePrecognitive($context);

        return new EmptyResponse(204, [Precognition::SUCCESS_HEADER => 'true']);
    }
}
