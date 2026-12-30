<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Flarum\Extend;
use Flarum\Formatter\Formatter;
use Flarum\Testing\integration\RefreshesFormatterCache;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class FormatterTest extends TestCase
{
    use RefreshesFormatterCache;

    protected function getFormatter()
    {
        return $this->app()->getContainer()->make(Formatter::class);
    }

    #[Test]
    public function custom_formatter_config_doesnt_work_by_default()
    {
        $formatter = $this->getFormatter();

        $this->assertEquals('<t>[B]something[/B]</t>', $formatter->parse('[B]something[/B]'));
    }

    #[Test]
    public function custom_formatter_config_works_if_added_with_closure()
    {
        $this->extend((new Extend\Formatter)->configure(function ($config): void {
            $config->BBCodes->addFromRepository('B');
        }));

        $formatter = $this->getFormatter();

        $this->assertEquals('<b>something</b>', $formatter->render($formatter->parse('[B]something[/B]')));
    }

    #[Test]
    public function custom_formatter_config_works_if_added_with_invokable_class()
    {
        $this->extend((new Extend\Formatter)->configure(InvokableConfig::class));

        $formatter = $this->getFormatter();

        $this->assertEquals('<b>something</b>', $formatter->render($formatter->parse('[B]something[/B]')));
    }

    #[Test]
    public function custom_formatter_parsing_doesnt_work_by_default()
    {
        $this->assertEquals('<t>Text&lt;a&gt;</t>', $this->getFormatter()->parse('Text<a>'));
    }

    #[Test]
    public function custom_formatter_parsing_works_if_added_with_closure()
    {
        $this->extend((new Extend\Formatter)->parse(function ($parser, $context, $text): string {
            return 'ReplacedText<a>';
        }));

        $this->assertEquals('<t>ReplacedText&lt;a&gt;</t>', $this->getFormatter()->parse('Text<a>'));
    }

    #[Test]
    public function custom_formatter_parsing_works_if_added_with_invokable_class()
    {
        $this->extend((new Extend\Formatter)->parse(InvokableParsing::class));

        $this->assertEquals('<t>ReplacedText&lt;a&gt;</t>', $this->getFormatter()->parse('Text<a>'));
    }

    #[Test]
    public function custom_formatter_unparsing_doesnt_work_by_default()
    {
        $this->assertEquals('Text<a>', $this->getFormatter()->unparse('<t>Text&lt;a&gt;</t>'));
    }

    #[Test]
    public function custom_formatter_unparsing_works_if_added_with_closure()
    {
        $this->extend((new Extend\Formatter)->unparse(function ($context, $xml): string {
            return '<t>ReplacedText&lt;a&gt;</t>';
        }));

        $this->assertEquals('ReplacedText<a>', $this->getFormatter()->unparse('<t>Text&lt;a&gt;</t>'));
    }

    #[Test]
    public function custom_formatter_unparsing_works_if_added_with_invokable_class()
    {
        $this->extend((new Extend\Formatter)->unparse(InvokableUnparsing::class));

        $this->assertEquals('ReplacedText<a>', $this->getFormatter()->unparse('<t>Text&lt;a&gt;</t>'));
    }

    #[Test]
    public function unparsing_callbacks_are_given_the_viewer_when_unparsing_for_one()
    {
        $viewers = [];

        $this->extend((new Extend\Formatter)->unparse(function ($context, $xml, ?User $viewer = null) use (&$viewers) {
            $viewers[] = $viewer;

            return $xml;
        }));

        $user = new User();

        $this->assertEquals('Text<a>', $this->getFormatter()->unparseFor($user, '<t>Text&lt;a&gt;</t>'));
        $this->assertEquals('Text<a>', $this->getFormatter()->unparse('<t>Text&lt;a&gt;</t>'));
        $this->assertSame([$user, null], $viewers);
    }

    #[Test]
    public function unparsing_for_a_viewer_works_with_callbacks_that_do_not_accept_one()
    {
        $this->extend((new Extend\Formatter)->unparse(InvokableUnparsing::class));

        $this->assertEquals('ReplacedText<a>', $this->getFormatter()->unparseFor(new User(), '<t>Text&lt;a&gt;</t>'));
    }

    #[Test]
    public function custom_formatter_rendering_doesnt_work_by_default()
    {
        $this->assertEquals('Text', $this->getFormatter()->render('<p>Text</p>'));
    }

    #[Test]
    public function custom_formatter_rendering_works_if_added_with_closure()
    {
        $this->extend((new Extend\Formatter)->render(function ($renderer, $context, $xml, $request): string {
            return '<html>ReplacedText</html>';
        }));

        $this->assertEquals('ReplacedText', $this->getFormatter()->render('<html>Text</html>'));
    }

    #[Test]
    public function custom_formatter_rendering_works_if_added_with_invokable_class()
    {
        $this->extend((new Extend\Formatter)->render(InvokableRendering::class));

        $this->assertEquals('ReplacedText', $this->getFormatter()->render('<html>Text</html>'));
    }
}

class InvokableConfig
{
    public function __invoke($config)
    {
        $config->BBCodes->addFromRepository('B');
    }
}

class InvokableParsing
{
    public function __invoke($parser, $context, $text)
    {
        return 'ReplacedText<a>';
    }
}

class InvokableUnparsing
{
    public function __invoke($context, $xml)
    {
        return '<t>ReplacedText&lt;a&gt;</t>';
    }
}

class InvokableRendering
{
    public function __invoke($renderer, $context, $xml, $request)
    {
        return '<html>ReplacedText</html>';
    }
}
