<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview;

use DOMElement;
use DOMXPath;
use s9e\TextFormatter\Configurator\Helpers\AVTHelper;
use s9e\TextFormatter\Configurator\Helpers\TemplateParser;

/**
 * Serializes TextFormatter's internal representation of a template into JavaScript that appends HTML
 * to `out`, as TextFormatter's own serializer does in PHP for the server's renderer.
 *
 * @internal
 */
class Serializer
{
    /**
     * Delimit appended expressions until mergeOutput() joins them. String literals never contain
     * control characters, which are always escaped.
     */
    protected const OUTPUT_START = "\x01";
    protected const OUTPUT_END = "\x02";

    protected const STRING_REGEXP = '"(?:[^"\\\\]|\\\\.)*+"';

    protected XPathConvertor $convertor;

    protected DOMXPath $xpath;

    /**
     * The runtime function that escapes the text of rendered nodes, or an empty string where they are
     * rendered as HTML.
     */
    protected string $textEscaper = '';

    /**
     * IDs of the elements that may declare the same attribute twice, as keys.
     *
     * @var array<string, true>
     */
    protected array $overrides = [];

    /**
     * Whether each element is void ("yes", "no" or "maybe"), by ID.
     *
     * @var array<string, string>
     */
    protected array $isVoid = [];

    /**
     * Names of the template's local variables, as keys.
     *
     * @var array<string, true>
     */
    protected array $vars = [];

    public function __construct()
    {
        $this->convertor = new XPathConvertor;
    }

    /**
     * Slashes that could close a script element or start a comment are escaped: JsCompiler removes
     * source map comments wherever they are.
     */
    public static function encodeString(string $value): string
    {
        return str_replace(['</', '//'], ['<\\/', '/\\/'], json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function serialize(DOMElement $ir): string
    {
        $this->isVoid = [];
        $this->overrides = [];
        $this->textEscaper = '';
        $this->vars = [];
        $this->xpath = new DOMXPath($ir->ownerDocument);

        foreach ($this->query('//element') as $element) {
            $id = $element->getAttribute('id');
            $this->isVoid[$id] = $element->getAttribute('void');

            if ($this->hasOverrides($element)) {
                $this->overrides[$id] = true;
            }
        }

        $js = $this->mergeOutput($this->serializeChildren($ir));

        return $this->vars ? '{let '.implode(',', array_keys($this->vars)).';'.$js.'}' : $js;
    }

    /**
     * The value is not escaped.
     */
    protected function convertAttributeValueTemplate(string $value): string
    {
        $js = '""';

        foreach (AVTHelper::parse($value) as [$type, $content]) {
            $js .= '+'.($type === 'literal' ? self::encodeString($content) : '('.$this->convertor->convertXPath($content).')');
        }

        return $js;
    }

    /**
     * The name of an attribute or element, which can be an attribute value template.
     */
    protected function convertNodeName(string $name): string
    {
        return str_contains($name, '{')
            ? 'escapeAttribute('.$this->convertAttributeValueTemplate($name).')'
            : self::encodeString(htmlspecialchars($name, ENT_QUOTES));
    }

    protected function hasOverrides(DOMElement $element): bool
    {
        $nodes = [];

        foreach ($this->query('.//attribute|.//copyOfAttributes', $element) as $node) {
            if (! $this->query('ancestor::element[1]', $node)[0]->isSameNode($element)) {
                continue;
            }

            // The names of copied and dynamic attributes aren't known: they may be any other.
            $name = strtolower($node->getAttribute('name'));
            if (str_contains($name, '{')) {
                $name = '';
            }

            foreach ($nodes as [$otherName, $otherNode]) {
                if (($name === '' || $otherName === '' || $name === $otherName) && ! $this->isExclusive($node, $otherNode)) {
                    return true;
                }
            }

            $nodes[] = [$name, $node];
        }

        return false;
    }

    protected function isExclusive(DOMElement $node1, DOMElement $node2): bool
    {
        $ancestors = $this->query('ancestor::*', $node1);
        $otherAncestors = $this->query('ancestor::*', $node2);

        do {
            $ancestor = array_pop($ancestors);
        } while (! in_array($ancestor, $otherAncestors, true));

        return $ancestor->localName === 'switch';
    }

    /**
     * Whether the switch compares its key to a number: "01" equals 1 in XPath, but not in a
     * JavaScript switch.
     */
    protected function hasNumericBranch(DOMElement $switch): bool
    {
        foreach ($this->query('case[@branch-values]', $switch) as $case) {
            if (array_filter($this->branchValues($case), is_numeric(...))) {
                return true;
            }
        }

        return false;
    }

    protected function branchValues(DOMElement $case): array
    {
        return unserialize($case->getAttribute('branch-values'), ['allowed_classes' => false]);
    }

    /**
     * Whether the nodes being serialized can only output text.
     */
    protected function isTextOnly(): bool
    {
        return in_array($this->textEscaper, ['escapeAttribute', 'String'], true);
    }

    protected function mergeOutput(string $js): string
    {
        $js = str_replace(self::OUTPUT_END.self::OUTPUT_START, '+', $js);
        $js = str_replace([self::OUTPUT_START, self::OUTPUT_END], ['out+=', ';'], $js);

        return preg_replace_callback('('.self::STRING_REGEXP.'(?:\\+'.self::STRING_REGEXP.')*+)', function (array $m): string {
            preg_match_all('('.self::STRING_REGEXP.')', $m[0], $strings);

            return self::encodeString(implode('', array_map(json_decode(...), $strings[0])));
        }, $js);
    }

    protected function output(string $js): string
    {
        return self::OUTPUT_START.$js.self::OUTPUT_END;
    }

    protected function outputLiteral(string $value): string
    {
        return $this->output(self::encodeString($value));
    }

    /**
     * @return DOMElement[]
     */
    protected function query(string $query, ?DOMElement $context = null): array
    {
        return iterator_to_array($this->xpath->query($query, $context));
    }

    /**
     * @phpstan-impure It collects the template's local variables.
     */
    protected function serializeChildren(DOMElement $ir): string
    {
        $js = '';

        foreach ($ir->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $js .= $this->{'serialize'.ucfirst($node->localName)}($node);
            }
        }

        return $js;
    }

    /**
     * Serialize a node's children, whose text is escaped by the given runtime function.
     */
    protected function serializeTextContent(DOMElement $ir, string $escaper): string
    {
        $previous = $this->textEscaper;
        $this->textEscaper = $escaper;
        $js = $this->serializeChildren($ir);
        $this->textEscaper = $previous;

        return $js;
    }

    protected function serializeApplyTemplates(DOMElement $applyTemplates): string
    {
        $select = $applyTemplates->getAttribute('select');
        $js = $select === '' ? 'apply(node)' : 'forEach(evaluateNodes('.$this->convertor->exportXPath($select).',node),renderNode)';

        // Attributes, comments and scripts only get the text of the rendered nodes.
        return $this->textEscaper === '' ? $js.';' : $this->output($this->textEscaper.'(renderText(()=>'.$js.'))');
    }

    protected function serializeAttribute(DOMElement $attribute): string
    {
        if ($this->isTextOnly()) {
            return '';
        }

        $name = $attribute->getAttribute('name');
        $content = $this->serializeTextContent($attribute, 'escapeAttribute');
        $js = $this->outputLiteral(' ').$this->output($this->convertNodeName($name));

        // Boolean attributes such as "checked" have no value.
        if ($attribute->getAttribute('boolean') === 'yes' && ($content === '' || $content === $this->outputLiteral($name))) {
            return $js;
        }

        return $js.$this->outputLiteral('="').$content.$this->outputLiteral('"');
    }

    protected function serializeCloseTag(DOMElement $closeTag): string
    {
        if ($this->isTextOnly()) {
            return '';
        }

        $id = $closeTag->getAttribute('id');
        $js = (isset($this->overrides[$id]) ? 'mergeAttributes();' : '').$this->outputLiteral('>');

        if ($this->isVoid[$id] === 'maybe') {
            // Where the content starts, to remove it if the element turns out to be void.
            $this->vars['p'.$id] = true;
            $js .= 'p'.$id.'=out.length;';
        }

        if ($closeTag->hasAttribute('set')) {
            $this->vars['t'.$id] = true;
            $js .= 't'.$id.'=1;';
        }

        if ($closeTag->hasAttribute('check')) {
            $this->vars['t'.$id] = true;
            $js = 'if(!t'.$id.'){'.$js.'}';
        }

        return $js;
    }

    protected function serializeComment(DOMElement $comment): string
    {
        if ($this->isTextOnly()) {
            return '';
        }

        return $this->outputLiteral('<!--')
            .$this->output('escapeText(renderHTML(()=>{'.$this->serializeTextContent($comment, 'String').'}))')
            .$this->outputLiteral('-->');
    }

    protected function serializeCopyOfAttributes(DOMElement $copyOfAttributes): string
    {
        if ($this->isTextOnly()) {
            return '';
        }

        return 'for(const attribute of node.attributes){'
            .$this->outputLiteral(' ')
            .$this->output('attribute.name')
            .$this->outputLiteral('="')
            .$this->output('escapeAttribute(attribute.value)')
            .$this->outputLiteral('"')
            .'}';
    }

    protected function serializeElement(DOMElement $element): string
    {
        if ($this->isTextOnly()) {
            return $this->serializeChildren($element);
        }

        $js = '';
        $id = $element->getAttribute('id');
        $name = $this->convertNodeName($element->getAttribute('name'));

        if (str_contains($element->getAttribute('name'), '{')) {
            $this->vars['e'.$id] = true;
            $js .= 'e'.$id.'='.$name.';';
            $name = 'e'.$id;
        }

        // The HTML parser doesn't decode the content of these elements.
        $escaper = match (strtolower($element->getAttribute('name'))) {
            'script' => 'escapeScript',
            'style' => 'escapeStyle',
            default => $this->textEscaper,
        };

        $js .= $this->outputLiteral('<').$this->output($name).$this->serializeTextContent($element, $escaper);
        $endTag = $this->outputLiteral('</').$this->output($name).$this->outputLiteral('>');

        return match ($this->isVoid[$id]) {
            'yes' => $js,
            'maybe' => $js.'if('.str_replace('/Di', '/i', TemplateParser::$voidRegexp).'.test('.$name.')){out=out.slice(0,p'.$id.');}else{'.$endTag.'}',
            default => $js.$endTag,
        };
    }

    protected function serializeOutput(DOMElement $output): string
    {
        $context = $output->getAttribute('escape');

        if ($output->getAttribute('type') === 'xpath') {
            $escaper = $this->textEscaper ?: ($context === 'raw' ? 'String' : 'escapeText');

            return $this->output($escaper.'('.$this->convertor->convertXPath($output->textContent).')');
        }

        $isRaw = $context === 'raw' || in_array($this->textEscaper, ['escapeScript', 'escapeStyle', 'String'], true);

        return $this->outputLiteral(
            $isRaw ? $output->textContent : htmlspecialchars($output->textContent, $context === 'attribute' ? ENT_COMPAT : ENT_NOQUOTES)
        );
    }

    protected function serializeSwitch(DOMElement $switch): string
    {
        if ($switch->hasAttribute('branch-key') && count($this->query('case[@test]', $switch)) > 1 && ! $this->hasNumericBranch($switch)) {
            return $this->serializeBranchTable($switch);
        }

        $js = '';

        foreach ($this->query('case', $switch) as $i => $case) {
            $js .= $i ? 'else' : '';

            if ($case->hasAttribute('test')) {
                $js .= ($i ? ' ' : '').'if('.$this->convertor->convertCondition($case->getAttribute('test')).')';
            }

            $js .= '{'.$this->serializeChildren($case).'}';
        }

        return $js;
    }

    protected function serializeBranchTable(DOMElement $switch): string
    {
        $js = 'switch('.$this->convertor->convertBranchKey($switch->getAttribute('branch-key')).'){';

        foreach ($this->query('case[@branch-values]', $switch) as $case) {
            foreach ($this->branchValues($case) as $value) {
                $js .= 'case '.self::encodeString((string) $value).':';
            }

            $js .= $this->serializeChildren($case).'break;';
        }

        foreach ($this->query('case[not(@branch-values)]', $switch) as $case) {
            $js .= 'default:'.$this->serializeChildren($case);
        }

        return $js.'}';
    }
}
