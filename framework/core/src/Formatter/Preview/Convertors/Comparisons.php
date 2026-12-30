<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview\Convertors;

use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor\Convertors\Comparisons as BaseComparisons;

/**
 * @internal
 */
class Comparisons extends BaseComparisons
{
    public function parseEq($expr1, $operator, $expr2): string
    {
        $parsed = [$this->parser->parse($expr1), $this->parser->parse($expr2)];
        $attributes = 0;

        // A missing attribute is an empty node-set, for which every comparison is false.
        foreach ($parsed as $i => $operand) {
            if ($operand['match'] === 'Attribute') {
                $attributes++;
                $parsed[$i]['value'] = 'node.'.str_replace('(node,', '(', $operand['value']);
            }
        }

        if ($operator === '!=' && $attributes > 0) {
            return 'isDifferent('.$parsed[0]['value'].','.$parsed[1]['value'].')';
        }

        if ($attributes === 2) {
            return 'isEqual('.$parsed[0]['value'].','.$parsed[1]['value'].')';
        }

        if (! $this->isString($parsed[0]) || ! $this->isString($parsed[1])) {
            return $this->toNumber($parsed[0]).$operator[0].'=='.$this->toNumber($parsed[1]);
        }

        return $parsed[0]['value'].$operator[0].'=='.$parsed[1]['value'];
    }

    protected function convertComparison($expr1, $operator, $expr2): string
    {
        return $this->toNumber($this->parser->parse($expr1)).$operator.$this->toNumber($this->parser->parse($expr2));
    }

    protected function isString(array $parsed): bool
    {
        return in_array('String', $parsed['groups'], true);
    }

    protected function toNumber(array $parsed): string
    {
        return $this->isString($parsed) ? 'toNumber('.$parsed['value'].')' : $parsed['value'];
    }
}
