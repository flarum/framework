<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview;

use Flarum\Formatter\Preview\Convertors\BooleanFunctions;
use Flarum\Formatter\Preview\Convertors\Comparisons;
use Flarum\Formatter\Preview\Convertors\Core;
use Flarum\Formatter\Preview\Convertors\Math;
use Flarum\Formatter\Preview\Convertors\StringFunctions;
use Flarum\Formatter\Preview\Convertors\StringManipulation;
use Flarum\Formatter\Preview\Convertors\Substring;
use RuntimeException;
use s9e\TextFormatter\Configurator\RecursiveParser;
use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor as PHPXPathConvertor;
use s9e\TextFormatter\Configurator\RendererGenerators\PHP\XPathConvertor\Convertors\BooleanOperators;

/**
 * Converts XPath to JavaScript. What has no native equivalent is evaluated by the browser, whose
 * XPath support does not depend on XSLT.
 *
 * @internal
 */
class XPathConvertor extends PHPXPathConvertor
{
    public function convertBranchKey(string $expr): string
    {
        // A missing attribute is null here, so that it doesn't match an empty string.
        if (preg_match('(^\\s*@([-\\w]+)\\s*$)D', $expr, $m)) {
            return 'node.getAttribute('.Serializer::encodeString($m[1]).')';
        }

        return 'String('.$this->convertXPath($expr).')';
    }

    public function convertCondition($expr): string
    {
        $expr = trim($expr);

        // The context node always exists.
        if ($expr === '.') {
            return 'true';
        }

        try {
            // XPath and JavaScript agree on which strings and numbers are true.
            return $this->getParser()->parse($this->castOperands($expr))['value'];
        } catch (RuntimeException) {
            return 'evaluateBoolean('.$this->exportXPath($expr).',node)';
        }
    }

    public function convertXPath($expr): string
    {
        $expr = trim($expr);

        try {
            return $this->getParser()->parse($expr)['value'];
        } catch (RuntimeException) {
            return 'evaluateString('.$this->exportXPath($expr).',node)';
        }
    }

    public function exportXPath($expr): string
    {
        // These are XSLT's own, browsers don't have them in XPath.
        if (preg_match('((?:"[^"]*"|\'[^\']*\')(*SKIP)(*FAIL)|(?<![$:.@\\w]|[a-z]-)(?:format-number|generate-id|key|system-property|document|unparsed-entity-uri|element-available|function-available)\\s*\\()', $expr)) {
            throw new RuntimeException("Unsupported XPath function in '$expr'");
        }

        return implode('+', array_map(
            fn (array $token): string => $this->{'exportXPath'.$token[0]}($token[1]),
            $this->tokenizeXPathForExport($expr)
        ));
    }

    /**
     * Wrap the attributes and parameters used as operands of a boolean expression in boolean(), which
     * means the same and can be converted more often.
     */
    protected function castOperands(string $expr): string
    {
        $operand = '((?:"[^"]*"|\'[^\']*\')(*SKIP)(*FAIL)'
            // The start of the expression or an operator, followed by any number of parentheses.
            .'|((?:^|(?<![-$:.@\\w])(?:and|or)(?![-:.\\w]))(?:\\s|\\(|\\bnot\\s*\\()*+)'
            .'([$@][-.\\w\\x80-\\xFF]++|@\\*)'
            .'(?=[\\s\\)]*+(?:$|(?:and|or)(?![-:.\\w]))))';

        return preg_replace(
            '((?:"[^"]*"|\'[^\']*\')(*SKIP)(*FAIL)|not\\s*\\(\\s*boolean\\(([$@][-\\w]+)\\)\\s*\\))',
            'not($1)',
            // An operator can be directly followed by its operand, e.g. "@a and@b".
            preg_replace_callback($operand, fn (array $m): string => $m[1].(preg_match('(\\w$)D', $m[1]) ? ' ' : '').'boolean('.$m[2].')', $expr)
        );
    }

    protected function exportXPathCurrent(): string
    {
        return 'getNodePath(node)';
    }

    /**
     * An attribute of the current node, as its value: locating the node again for each node that a
     * predicate filters is slow.
     */
    protected function exportXPathCurrentAttribute(string $expr): string
    {
        return 'exportAttribute(node,'.Serializer::encodeString(substr($expr, 1 + strpos($expr, '@'))).')';
    }

    protected function exportXPathLast(): string
    {
        return 'last';
    }

    protected function exportXPathPosition(): string
    {
        return 'position';
    }

    protected function exportXPathFragment($fragment): string
    {
        return Serializer::encodeString($fragment);
    }

    protected function exportXPathParam($param): string
    {
        return 'exportString(params['.Serializer::encodeString(ltrim($param, '$')).'])';
    }

    protected function getDefaultParser(): RecursiveParser
    {
        $parser = new RecursiveParser;
        $parser->setMatchers([
            new StringFunctions($parser),
            new BooleanFunctions($parser),
            new BooleanOperators($parser),
            new Comparisons($parser),
            new Core($parser),
            new Math($parser),
            new Substring($parser),
            new StringManipulation($parser),
        ]);

        return $parser;
    }

    protected function tokenizeXPathForExport($expr): array
    {
        // Node-sets compared to a boolean can't be replaced with a string.
        $booleans = '(?:boolean|contains|false|lang|not|starts-with|true)\\s*\\(';
        $canInline = ! preg_match('(=\\s*'.$booleans.'|\\b'.$booleans.'[^()]*\\)\\s*!?=)', $expr);

        $tokens = [];
        $depth = 0;

        preg_match_all('("[^"]*"|\'[^\']*\'|'
            .'(?<=[=<>])\\s*+current\\(\\)/@[-\\w]++(?!\\s*[-+*/:|\\[])|current\\(\\)/@[-\\w]++(?=\\s*[=!<>])|'
            .'(?<![$:.@\\w]|[a-z]-)(?:current|last|position)\\s*\\(\\s*\\)|\\$[-.\\w\\x80-\\xFF]+|.)s', $expr, $matches);

        foreach ($matches[0] as $token) {
            $type = 'Fragment';

            if ($token[0] === '$' && $token !== '$') {
                $type = 'Param';
            } elseif ($depth > 0 && $canInline && preg_match('(^\\s*current\\(\\)/@)', $token)) {
                $type = 'CurrentAttribute';
            } elseif (preg_match('(^\\s*current\\(\\)(/@.*))s', $token, $m)) {
                if ($depth > 0) {
                    $tokens[] = ['Current', 'current()'];
                }
                $token = ($depth > 0 ? '' : '.').$m[1];
            } elseif (preg_match('(^(current|last|position)\\s*\\()', $token, $m)) {
                // Inside a predicate, last() and position() are about the nodes it filters. Outside of
                // one, current() is the context node.
                if ($m[1] === 'current') {
                    $type = $depth > 0 ? 'Current' : 'Fragment';
                    $token = $depth > 0 ? $token : '.';
                } elseif ($depth === 0) {
                    $type = ucfirst($m[1]);
                }
            }

            $depth += ($token === '[') <=> ($token === ']');

            $i = count($tokens) - 1;

            if ($type === 'Fragment' && $i >= 0 && $tokens[$i][0] === 'Fragment') {
                $tokens[$i][1] .= $token;
            } else {
                $tokens[] = [$type, $token];
            }
        }

        return $tokens;
    }
}
