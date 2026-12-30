<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview\Convertors;

use Flarum\Formatter\Preview\Serializer;
use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor\Convertors\Core as BaseCore;

/**
 * @internal
 */
class Core extends BaseCore
{
    public function getMatchers(): array
    {
        return ['String:Parameter' => '\\$([-\\w]+)'] + parent::getMatchers();
    }

    public function parseAttribute($attrName): string
    {
        return 'getAttribute(node,'.Serializer::encodeString($attrName).')';
    }

    public function parseDot(): string
    {
        return 'node.textContent';
    }

    public function parseLiteralString($string): string
    {
        return Serializer::encodeString(substr($string, 1, -1));
    }

    public function parseLocalName(): string
    {
        return 'node.localName';
    }

    public function parseName(): string
    {
        return 'node.nodeName';
    }

    public function parseParameter($paramName): string
    {
        return 'params['.Serializer::encodeString($paramName).']';
    }
}
