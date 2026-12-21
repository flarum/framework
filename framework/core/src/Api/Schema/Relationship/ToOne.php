<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Schema\Relationship;

use Flarum\Api\Schema\Concerns\FlarumRelationship;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Laravel\Field\ToOne as BaseToOne;

class ToOne extends BaseToOne
{
    use FlarumRelationship;

    public function deserializeValue(mixed $value, Context $context): mixed
    {
        // A custom deserializer gets the value as it was sent.
        if (! $this->deserializer && count($this->collections) === 1 && is_array($value['data'] ?? null)) {
            $value['data']['type'] ??= $this->collections[0];
        }

        return parent::deserializeValue($value, $context);
    }
}
