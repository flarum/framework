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
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * A `204` means that the actor may use the endpoint and the input is valid, not
 * that the write would succeed: the action, field setters, `after()` hooks and
 * the resource's `creating()`, `updating()` and `saving()` don't run.
 */
trait HandlesPrecognition
{
    protected bool $precognitive = false;

    /**
     * Only switch this on when the `before()` hooks and validation rules can run without a save.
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
     * The action up to and including validation, `before()` hooks included, without side effects.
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

        $this->validatePrecognitive($this->authorizedContext($context));

        return new EmptyResponse(204, [Precognition::SUCCESS_HEADER => 'true']);
    }
}
