<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview\Convertors;

use Flarum\Formatter\Preview\Serializer;
use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor\Convertors\BooleanFunctions as BaseBooleanFunctions;

/**
 * @internal
 */
class BooleanFunctions extends BaseBooleanFunctions
{
    public function parseHasAttribute($expr): string
    {
        return 'node.hasAttribute('.Serializer::encodeString($this->getAttributeName($expr)).')';
    }

    public function parseHasAttributes(): string
    {
        return 'node.attributes.length>0';
    }

    public function parseNotAttribute($expr): string
    {
        return '!'.$this->parseHasAttribute($expr);
    }
}
