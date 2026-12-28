<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview\Convertors;

use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor\Convertors\Math as BaseMath;

/**
 * @internal
 */
class Math extends BaseMath
{
    protected function convertOperation($expr1, $operator, $expr2): string
    {
        $expr2 = $this->convertOperand($expr2);

        // Two consecutive minus signs would be a decrement.
        if ($operator === '-' && $expr2[0] === '-') {
            $operator .= ' ';
        }

        return $this->convertOperand($expr1).$operator.$expr2;
    }

    protected function convertOperand(string $expr): string
    {
        $parsed = $this->parser->parse($expr);

        return match (true) {
            in_array('String', $parsed['groups'], true) => 'toNumber('.$parsed['value'].')',
            in_array('Boolean', $parsed['groups'], true) => 'Number('.$parsed['value'].')',
            default => $parsed['value'],
        };
    }
}
