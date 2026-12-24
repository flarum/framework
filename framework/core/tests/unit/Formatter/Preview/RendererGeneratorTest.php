<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Formatter\Preview;

use Flarum\Formatter\Formatter;
use Flarum\Formatter\Preview\JavaScript;
use Flarum\Formatter\Preview\RendererGenerator;
use Flarum\Foundation\Config;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Configurator\Items\UnsafeTemplate;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

final class RendererGeneratorTest extends TestCase
{
    /**
     * @param array<string, string> $templates
     * @param array<string, string> $params
     */
    private function generate(array $templates, array $params = [], ?callable $onUnsupported = null): string
    {
        $configurator = new Configurator;

        foreach ($templates as $tagName => $template) {
            $configurator->tags->add($tagName)->template = new UnsafeTemplate($template);
        }

        foreach ($params as $name => $value) {
            $configurator->rendering->parameters[$name] = $value;
        }

        return (new RendererGenerator($onUnsupported ? $onUnsupported(...) : null))->generate($configurator->rendering);
    }

    private function runJs(string $js): string
    {
        $node = (new ExecutableFinder)->find('node');

        if ($node === null) {
            $this->markTestSkipped('Node.js is not available.');
        }

        $process = new Process([$node, '-']);
        $process->setInput($js);
        $process->mustRun();

        return trim($process->getOutput());
    }

    #[Test]
    #[DataProvider('templates')]
    public function it_converts_templates(string $template, string $js): void
    {
        $this->assertStringContainsString('case "X":'.$js."break;\n", $this->generate(['X' => $template]));
    }

    public static function templates(): array
    {
        return [
            'consecutive output is merged' => [
                '<div class="a"><b>x</b><xsl:apply-templates/></div>',
                'out+="<div class=\"a\"><b>x<\/b>";apply(node);out+="<\/div>";',
            ],
            'values are escaped' => [
                '<i title="{@a}"><xsl:value-of select="@b"/></i>',
                'out+="<i title=\""+escapeAttribute(getAttribute(node,"a"))+"\">"+escapeText(getAttribute(node,"b"))+"<\/i>";',
            ],
            'an attribute only gets the text of rendered nodes, escaped' => [
                '<i><xsl:attribute name="title"><xsl:apply-templates/></xsl:attribute></i>',
                'out+="<i title=\""+escapeAttribute(renderText(()=>apply(node)))+"\"><\/i>";',
            ],
            'selected nodes' => [
                '<xsl:apply-templates select="Y"/>',
                'forEach(evaluateNodes("Y",node),renderNode);',
            ],
            'conditions' => [
                '<xsl:if test="@a">x</xsl:if>',
                'if(node.hasAttribute("a")){out+="x";}',
            ],
            'comparisons with several values of one expression' => [
                '<xsl:choose><xsl:when test="@a=\'b\'">1</xsl:when><xsl:when test="@a=\'c\' or @a=\'d\'">2</xsl:when><xsl:otherwise>3</xsl:otherwise></xsl:choose>',
                'switch(node.getAttribute("a")){case "b":out+="1";break;case "c":case "d":out+="2";break;default:out+="3";}',
            ],
            'comparisons with numbers, where "01" equals 1' => [
                '<xsl:choose><xsl:when test="@a=1">1</xsl:when><xsl:when test="@a=2">2</xsl:when></xsl:choose>',
                'if(toNumber(node.getAttribute("a"))===1){out+="1";}else if(toNumber(node.getAttribute("a"))===2){out+="2";}',
            ],
            'an element whose name is only known when it is rendered' => [
                '<xsl:element name="{@a}">x</xsl:element>',
                '{let e1,p1;e1=escapeAttribute(""+(getAttribute(node,"a")));out+="<"+e1+">";p1=out.length;out+="x";if(/^(?:area|base|br|col|command|embed|hr|img|input|keygen|link|meta|param|source|track|wbr)$/i.test(e1)){out=out.slice(0,p1);}else{out+="<\/"+e1+">";}}',
            ],
            'an attribute that replaces another' => [
                '<hr class="x"><xsl:if test="@a"><xsl:attribute name="class">y</xsl:attribute></xsl:if></hr>',
                'out+="<hr class=\"x\"";if(node.hasAttribute("a")){out+=" class=\"y\"";}mergeAttributes();out+=">";',
            ],
            'attributes in different branches, which never replace each other' => [
                '<hr><xsl:choose><xsl:when test="@a"><xsl:attribute name="class">x</xsl:attribute></xsl:when><xsl:otherwise><xsl:attribute name="class">y</xsl:attribute></xsl:otherwise></xsl:choose></hr>',
                'out+="<hr";if(node.hasAttribute("a")){out+=" class=\"x\"";}else{out+=" class=\"y\"";}out+=">";',
            ],
            'copied attributes' => [
                '<hr><xsl:copy-of select="@*"/></hr>',
                'out+="<hr";for(const attribute of node.attributes){out+=" "+attribute.name+"=\""+escapeAttribute(attribute.value)+"\"";}out+=">";',
            ],
            'scripts' => [
                '<script>"<xsl:value-of select="@a"/>">1</script>',
                'out+="<script>\""+escapeScript(getAttribute(node,"a"))+"\">1<\/script>";',
            ],
            'styles' => [
                '<style>a&gt;b{color:<xsl:value-of select="@a"/>}</style>',
                'out+="<style>a>b{color:"+escapeStyle(getAttribute(node,"a"))+"}<\/style>";',
            ],
            'comments' => [
                '<xsl:comment>&amp;<xsl:value-of select="@a"/></xsl:comment>',
                'out+="<!--"+escapeText(renderHTML(()=>{out+="&"+String(getAttribute(node,"a"));}))+"-->";',
            ],
        ];
    }

    #[Test]
    public function the_generated_code_is_valid_javascript(): void
    {
        $templates = [];

        foreach (array_values(self::templates()) as $i => [$template]) {
            $templates['X'.$i] = $template;
        }

        $js = $this->generate($templates, ['p' => 'v']).'new XSLTProcessor().setParameter(null, "p", 1); console.log("OK");';

        $this->assertSame('OK', $this->runJs($js));
    }

    #[Test]
    public function tags_with_the_same_template_share_its_code(): void
    {
        $this->assertStringContainsString('case "X":case "Y":out+="<hr>";break;', $this->generate(['X' => '<hr/>', 'Y' => '<hr/>']));
    }

    #[Test]
    public function elements_named_after_their_tag_share_one_case(): void
    {
        $js = $this->generate([
            'B' => '<b><xsl:apply-templates/></b>',
            'I' => '<i><xsl:apply-templates/></i>',
            'STYLE' => '<style><xsl:apply-templates/></style>',
        ]);

        $this->assertStringContainsString('case "B":case "I":case "p":{const name=node.nodeName.toLowerCase();', $js);
        $this->assertStringContainsString('case "STYLE":out+="<style>"+escapeStyle(', $js);
    }

    #[Test]
    public function only_the_runtime_functions_that_are_used_are_included(): void
    {
        $js = $this->generate(['X' => '<i title="{@a}"/>']);

        $this->assertStringContainsString('function escapeAttribute(', $js);
        $this->assertStringNotContainsString('function translate(', $js);
        $this->assertStringNotContainsString('function getNodePath(', $js);
    }

    #[Test]
    public function parameters_are_exported_as_strings_that_are_safe_in_a_script(): void
    {
        $this->assertStringContainsString(
            'const params = {["a-b"]:"5",["x"]:"<\/script>"};',
            $this->generate([], ['a-b' => '5', 'x' => '</script>'])
        );
    }

    #[Test]
    public function core_does_not_take_a_directive_in_a_template_for_its_own(): void
    {
        // JsCompiler removes "//# sourceMappingURL=..." up to the end of the line.
        $this->assertStringNotContainsString('//# source', $this->generate(['X' => '<script>//# sourceMappingURL=x.js.map</script>']));
    }

    #[Test]
    #[DataProvider('unsupportedTemplates')]
    public function a_template_that_cannot_be_converted_is_reported_and_only_shows_its_content(string $template): void
    {
        $reported = [];

        $js = $this->generate(
            ['X' => $template, 'Y' => '<hr/>'],
            onUnsupported: function (string $tagName, Throwable $e) use (&$reported): void {
                $reported[] = $tagName;
            }
        );

        $this->assertSame(['X'], $reported);
        $this->assertStringNotContainsString('case "X"', $js);
        $this->assertStringContainsString('case "Y":out+="<hr>";break;', $js);
    }

    public static function unsupportedTemplates(): array
    {
        return [
            ['<b><xsl:for-each select="Y">x</xsl:for-each></b>'],
            ['<b><xsl:value-of select="format-number(@a, \'0.00\')"/></b>'],
        ];
    }

    #[Test]
    public function the_preview_does_not_use_the_browsers_xslt(): void
    {
        $configurator = new Configurator;
        $configurator->Litedown;
        $configurator->javascript = new JavaScript($configurator);
        $configurator->javascript->exports = ['preview'];

        $js = $configurator->javascript->getParser();

        $this->assertStringContainsString('const XSLTProcessor = (() => {', $js);
        $this->assertStringNotContainsString('http://www.w3.org/1999/XSL/Transform', $js);
    }

    #[Test]
    public function the_forums_minified_preview_loads_and_converts_every_template(): void
    {
        $warnings = [];
        $configurator = null;

        $formatter = new Formatter(new Repository(new ArrayStore), sys_get_temp_dir(), new Config(['url' => 'http://localhost']));
        $formatter->addConfigurationCallback(function (Configurator $c) use (&$configurator, &$warnings): void {
            $configurator = $c;
            $c->Litedown;
            // As a theme may do: core adds more copies of attributes to it.
            $c->tags['URL']->template = '<a href="{@url}"><xsl:copy-of select="@*"/><xsl:apply-templates/></a>';
            $c->javascript->onUnsupportedTemplate = function (string $tagName) use (&$warnings): void {
                $warnings[] = $tagName;
            };
        });

        $js = $formatter->getJs();

        $this->assertInstanceOf(JavaScript::class, $configurator->javascript);
        $this->assertSame([], $warnings);

        $dom = 'globalThis.window = {}; globalThis.DOMParser = class { parseFromString() { return {}; } };';
        $this->assertSame('function', $this->runJs($dom.$js.'console.log(typeof window.s9e.TextFormatter.preview);'));
    }

    #[Test]
    #[DataProvider('runtimeCalls')]
    public function the_runtime_functions_follow_xpath_and_html(string $call, string $json): void
    {
        $runtime = file_get_contents(__DIR__.'/../../../../src/Formatter/Preview/runtime.js');

        $this->assertSame($json, $this->runJs($runtime.'console.log(JSON.stringify('.$call.'));'));
    }

    public static function runtimeCalls(): array
    {
        return [
            ['escapeAttribute("<\\"&>")', '"&lt;&quot;&amp;&gt;"'],
            ['escapeText("<\\"&>")', '"&lt;\\"&amp;&gt;"'],
            ['escapeScript("i < limit")', '"i < limit"'],
            ['escapeScript("<")', '"\\\\u003C"'],
            ['escapeScript("</script>")', '"\\\\u003C/script>"'],
            ['escapeStyle("</style>")', '"\\\\3C /style>"'],
            ['exportString("a")', '"\'a\'"'],
            ['exportString("it\'s")', '"concat(\'it\',\\"\'\\",\'s\')"'],
            ['isDifferent(null, "a")', 'false'],
            ['isDifferent("a", "b")', 'true'],
            ['isDifferent("01", 1)', 'false'],
            ['isEqual(null, null)', 'false'],
            ['isEqual("a", "a")', 'true'],
            ['exportString(undefined)', '"\'\'"'],
            ['normalizeSpace("  a \\n b ")', '"a b"'],
            // Examples from the XPath specification
            ['substring("12345", 2, 3)', '"234"'],
            ['substring("12345", 2)', '"2345"'],
            ['substring("12345", 1.5, 2.6)', '"234"'],
            ['substring("12345", 0, 3)', '"12"'],
            ['substring("12345", NaN, 3)', '""'],
            ['substring("12345", 1, NaN)', '""'],
            ['substring("12345", -42, Infinity)', '"12345"'],
            ['substring("12345", -Infinity, Infinity)', '""'],
            ['substringBefore("1999/04/01", "/")', '"1999"'],
            ['substringBefore("1999", "/")', '""'],
            ['substringAfter("1999/04/01", "/")', '"04/01"'],
            ['substringAfter("1999", "/")', '""'],
            ['translate("bar", "abc", "ABC")', '"BAr"'],
            ['translate("--aaa--", "abc-", "ABC")', '"AAA"'],
            ['translate("\\u{1F600}a", "\\u{1F600}", "x")', '"xa"'],
            ['toNumber(" -1.5 ")', '-1.5'],
            // NaN is serialized to null
            ['toNumber("")', 'null'],
            ['toNumber("1px")', 'null'],
            ['toNumber("0x1")', 'null'],
        ];
    }
}
