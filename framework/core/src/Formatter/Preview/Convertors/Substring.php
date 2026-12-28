<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview\Convertors;

use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor\Convertors\MultiByteStringManipulation as BaseSubstring;

/**
 * @internal
 */
class Substring extends BaseSubstring
{
    public function parseSubstring($exprString, $exprPos, $exprLen = null): string
    {
        $js = 'substring('.$this->recurse($exprString).','.$this->convertNumber($exprPos);

        return $js.($exprLen === null ? ')' : ','.$this->convertNumber($exprLen).')');
    }

    protected function convertNumber(string $expr): string
    {
        $parsed = $this->parser->parse($expr);

        return in_array('String', $parsed['groups'], true) ? 'toNumber('.$parsed['value'].')' : $parsed['value'];
    }
}
