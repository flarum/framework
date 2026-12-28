<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Formatter\Preview;

use Flarum\Formatter\Preview\XPathConvertor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class XPathConvertorTest extends TestCase
{
    #[Test]
    #[DataProvider('expressions')]
    public function it_converts_expressions(string $xpath, string $js): void
    {
        $this->assertSame($js, (new XPathConvertor)->convertXPath($xpath));
    }

    public static function expressions(): array
    {
        return [
            ['@foo', 'getAttribute(node,"foo")'],
            ['.', 'node.textContent'],
            ['name()', 'node.nodeName'],
            ['local-name()', 'node.localName'],
            ['$foo', 'params["foo"]'],
            ['$foo-bar', 'params["foo-bar"]'],
            ['"</script>"', '"<\\/script>"'],
            ['@a+1', 'toNumber(getAttribute(node,"a"))+1'],
            ['concat(@a,"-",@b)', 'getAttribute(node,"a")+"-"+getAttribute(node,"b")'],
            ['normalize-space(@a)', 'normalizeSpace(getAttribute(node,"a"))'],
            ['string-length(@a)', 'Array.from(getAttribute(node,"a")).length'],
            ['substring(@a,2,3)', 'substring(getAttribute(node,"a"),2,3)'],
            ['substring-after(@a,"/")', 'substringAfter(getAttribute(node,"a"),"/")'],
            ['substring-before(@a,"/")', 'substringBefore(getAttribute(node,"a"),"/")'],
            ['translate(@a,"b","c")', 'translate(getAttribute(node,"a"),"b","c")'],
            // Evaluated at runtime
            ['../@foo', 'evaluateString("../@foo",node)'],
            ['../*[@x=current()/@y]', 'evaluateString("../*[@x="+exportAttribute(node,"y")+"]",node)'],
            ['../*[current()/@y!=@x]', 'evaluateString("../*["+exportAttribute(node,"y")+"!=@x]",node)'],
            ['../*[@x = "current()/@y"]', 'evaluateString("../*[@x = \\"current()/@y\\"]",node)'],
            ['../*[current()/@y=true()]', 'evaluateString("../*["+getNodePath(node)+"/@y=true()]",node)'],
            ['../*[@x=current()/@y[.!=""]]', 'evaluateString("../*[@x="+getNodePath(node)+"/@y[.!=\\"\\"]]",node)'],
            ['../*[current()/@y]', 'evaluateString("../*["+getNodePath(node)+"/@y]",node)'],
            ['../*[@x=current()/@y+1]', 'evaluateString("../*[@x="+getNodePath(node)+"/@y+1]",node)'],
            ['current()/../@y', 'evaluateString("./../@y",node)'],
            ['position()', 'evaluateString(position,node)'],
            ['../*[position()=last()]', 'evaluateString("../*[position()=last()]",node)'],
            ['../*[@x=$y-z]', 'evaluateString("../*[@x="+exportString(params["y-z"])+"]",node)'],
        ];
    }

    #[Test]
    #[DataProvider('conditions')]
    public function it_converts_conditions(string $xpath, string $js): void
    {
        $this->assertSame($js, (new XPathConvertor)->convertCondition($xpath));
    }

    public static function conditions(): array
    {
        return [
            ['.', 'true'],
            ['@foo', 'node.hasAttribute("foo")'],
            ['not(@foo)', '!node.hasAttribute("foo")'],
            ['@*', 'node.attributes.length>0'],
            ['$foo', "params[\"foo\"]!==''"],
            ['not($foo-bar)', "params[\"foo-bar\"]===''"],
            ['@a and @b', 'node.hasAttribute("a")&&node.hasAttribute("b")'],
            ['(@a or@b)and@c', '(node.hasAttribute("a")||node.hasAttribute("b"))&&node.hasAttribute("c")'],
            ['string-length(@a)', 'Array.from(getAttribute(node,"a")).length'],
            ['contains(@a,"b")', '(getAttribute(node,"a")).includes("b")'],
            ['not(starts-with(@a,"b"))', '!(getAttribute(node,"a")).startsWith("b")'],
            // Missing attributes are neither equal nor different
            ['@a="b"', 'node.getAttribute("a")==="b"'],
            ['@a!="b"', 'isDifferent(node.getAttribute("a"),"b")'],
            ['@a=@b', 'isEqual(node.getAttribute("a"),node.getAttribute("b"))'],
            ['@a=1', 'toNumber(node.getAttribute("a"))===1'],
            ['@a>1', 'toNumber(getAttribute(node,"a"))>1'],
            // Operands must not be cast inside of string literals and function calls
            ['@a=" or @b" or @c', 'node.getAttribute("a")===" or @b"||node.hasAttribute("c")'],
            ['not(string(@a))', 'evaluateBoolean("not(string(@a))",node)'],
            ['starts-with(@a,(@b))', 'evaluateBoolean("starts-with(@a,(@b))",node)'],
            ["@a='not(boolean(@x))'", 'node.getAttribute("a")==="not(boolean(@x))"'],
            ['position()=last()', 'evaluateBoolean(position+"="+last,node)'],
            ['(@a)=1', 'evaluateBoolean("(@a)=1",node)'],
        ];
    }

    #[Test]
    public function a_branch_key_tells_a_missing_attribute_from_an_empty_one(): void
    {
        $convertor = new XPathConvertor;

        $this->assertSame('node.getAttribute("foo")', $convertor->convertBranchKey('@foo'));
        $this->assertSame('String(params["foo"])', $convertor->convertBranchKey('$foo'));
    }
}
