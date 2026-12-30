<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview;

use Closure;
use s9e\TextFormatter\Configurator\Helpers\TemplateParser;
use s9e\TextFormatter\Configurator\Rendering;
use Throwable;

/**
 * Generates an XSLTProcessor whose templates are compiled to JavaScript.
 *
 * @internal
 */
class RendererGenerator
{
    protected Serializer $serializer;

    /**
     * @param (Closure(string, Throwable): void)|null $onUnsupportedTemplate
     */
    public function __construct(protected ?Closure $onUnsupportedTemplate = null)
    {
        $this->serializer = new Serializer;
    }

    public function generate(Rendering $rendering): string
    {
        $renderNode = $this->renderNodeSource($rendering->getTemplates());

        return "const XSLTProcessor = (() => {\nlet out = '';\n"
            .'const params = '.$this->encodeParams($rendering->getAllParameters()).";\n"
            .$this->runtimeFor($renderNode)
            .$renderNode
            ."\nreturn class { importStylesheet() {} setParameter(ns, name, value) { params[name] = String(value); } transformToFragment(xml, doc) { return render(xml, doc); } };\n})();\n";
    }

    protected function encodeParams(array $params): string
    {
        $elements = [];

        foreach ($params as $name => $value) {
            // Computed names, so that "__proto__" is a regular property.
            $elements[] = '['.Serializer::encodeString((string) $name).']:'.Serializer::encodeString((string) $value);
        }

        return '{'.implode(',', $elements).'}';
    }

    /**
     * @param array<string, string> $templates
     */
    protected function renderNodeSource(array $templates): string
    {
        $cases = [];
        $wrappers = '';

        foreach ($templates as $tagName => $template) {
            $label = 'case '.Serializer::encodeString((string) $tagName).':';

            // Elements named after their tag that only wrap its content share one case.
            if (preg_match('(^<([a-z][a-z0-9]*)><xsl:apply-templates/></\\1>$)D', $template, $m)
                && $m[1] === strtolower((string) $tagName)
                && ! in_array($m[1], ['script', 'style'], true)
                && ! preg_match(TemplateParser::$voidRegexp, $m[1])) {
                $wrappers .= $label;
                continue;
            }

            $js = $this->serializeTemplate((string) $tagName, $template);

            if ($js !== 'apply(node);') {
                $cases[$js] = ($cases[$js] ?? '').$label;
            }
        }

        $switch = '';

        foreach ($cases as $js => $labels) {
            $switch .= $labels.$js."break;\n";
        }

        if ($wrappers !== '') {
            $switch .= $wrappers."{const name=node.nodeName.toLowerCase();out+='<'+name+'>';apply(node);out+='</'+name+'>';break;}\n";
        }

        // Only elements have templates: attributes and text render as text.
        return "function renderNode(node, position, last) {\n"
            ."if (node.nodeType > 1 && node.nodeType < 5) { out += escapeText(node.textContent); return; }\n"
            ."switch (node.nodeName) {\n".$switch."default:apply(node);\n}\n}";
    }

    /**
     * This runs while the server's parser and renderer are built as well, so a template that
     * can't be converted must not throw.
     */
    protected function serializeTemplate(string $tagName, string $template): string
    {
        try {
            /** @var \DOMDocument $ir TextFormatter's docblock names DOMDocument without its namespace */
            $ir = TemplateParser::parse($template);

            return $this->serializer->serialize($ir->documentElement);
        } catch (Throwable $e) {
            if ($this->onUnsupportedTemplate) {
                ($this->onUnsupportedTemplate)($tagName, $e);
            }

            return 'apply(node);';
        }
    }

    /**
     * The runtime functions that the given source needs, so that unused ones aren't sent to the browser.
     */
    protected function runtimeFor(string $source): string
    {
        preg_match_all('(^function (\\w+).*?^\\}\\n)ms', file_get_contents(__DIR__.'/runtime.js'), $m);
        $functions = array_combine($m[1], $m[0]);

        $used = [];
        $queue = ['render', ...$this->calledFunctions($source, $functions)];

        while ($name = array_pop($queue)) {
            if (! isset($used[$name])) {
                $used[$name] = true;
                array_push($queue, ...$this->calledFunctions($functions[$name], $functions));
            }
        }

        return implode('', array_intersect_key($functions, $used));
    }

    /**
     * @param array<string, string> $functions
     * @return string[]
     */
    protected function calledFunctions(string $source, array $functions): array
    {
        preg_match_all('(\\b(?:'.implode('|', array_keys($functions)).')(?=\\())', $source, $m);

        return array_unique($m[0]);
    }
}
