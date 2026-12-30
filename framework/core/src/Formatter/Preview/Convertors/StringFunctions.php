<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview\Convertors;

use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor\Convertors\SingleByteStringFunctions as BaseStringFunctions;

/**
 * @internal
 */
class StringFunctions extends BaseStringFunctions
{
    public function parseStringLength($expr = '.'): string
    {
        return 'Array.from('.$this->recurse($expr).').length';
    }

    protected function generateContains($haystack, $needle, $bool): string
    {
        return $this->generateCall('includes', $haystack, $needle, $bool);
    }

    protected function generateEndsWith($string, $substring, $bool): string
    {
        return $this->generateCall('endsWith', $string, $substring, $bool);
    }

    protected function generateStartsWith($string, $substring, $bool): string
    {
        return $this->generateCall('startsWith', $string, $substring, $bool);
    }

    protected function generateCall(string $method, string $string, string $substring, bool $bool): string
    {
        return ($bool ? '' : '!').'('.$this->recurse($string).').'.$method.'('.$this->recurse($substring).')';
    }
}
