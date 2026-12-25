<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Describe;

use Flarum\Api\Context;

/**
 * The context a resource's closures run in while its descriptor is built. The
 * request has the actor but no query, body or route parameters, and there is no real
 * record, so a closure that needs one can check `$context instanceof DescribeContext`.
 * One that throws counts as not visible, or as writable with the field marked `conditional`.
 */
class DescribeContext extends Context
{
    /**
     * @var 'create'|'update'|'show'|'index'|null
     */
    protected ?string $mode = null;

    /**
     * @return 'create'|'update'|'show'|'index'|null
     */
    public function mode(): ?string
    {
        return $this->mode;
    }

    /**
     * @param 'create'|'update'|'show'|'index' $mode
     */
    public function withMode(string $mode): static
    {
        $new = clone $this;
        $new->mode = $mode;

        return $new;
    }
}
