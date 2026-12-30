<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview\Convertors;

use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor\Convertors\SingleByteStringManipulation as BaseStringManipulation;

/**
 * @internal
 */
class StringManipulation extends BaseStringManipulation
{
    public function parseConcat($expr1, $expr2 = null): string
    {
        $js = $this->recurse($expr1);

        return $expr2 === null ? $js : $js.'+'.$this->recurse('concat('.ltrim($expr2, ',').')');
    }

    public function parseNormalizeSpace($expr): string
    {
        return 'normalizeSpace('.$this->recurse($expr).')';
    }

    public function parseSubstringAfter($expr, $str): string
    {
        return 'substringAfter('.$this->recurse($expr).','.$this->recurse($str).')';
    }

    public function parseSubstringBefore($expr1, $expr2): string
    {
        return 'substringBefore('.$this->recurse($expr1).','.$this->recurse($expr2).')';
    }

    public function parseTranslate($expr, $from, $to): string
    {
        return 'translate('.$this->recurse($expr).','.$this->recurse($from).','.$this->recurse($to).')';
    }
}
