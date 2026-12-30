<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\Foundation\Application;
use Less_Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The stylesheets compile the way Flarum compiles them: with less.php, after
 * core's, whose variables and mixins they use. Every extension's LESS goes into
 * one bundle, so one that doesn't compile takes the whole admin's CSS with it,
 * and less.js accepts things less.php doesn't: `minmax(min(100%, 280px), 1fr)`
 * is an "incompatible types" error here.
 */
final class StylesheetTest extends TestCase
{
    #[DataProvider('stylesheets')]
    public function test_it_compiles_under_less_php(string $file): void
    {
        if (! class_exists(Less_Parser::class)) {
            $this->markTestSkipped('wikimedia/less.php is not installed here.');
        }

        $parser = new Less_Parser(['compress' => false]);

        try {
            $parser->parse('@import "'.self::coreLess().'/common/variables"; @import "'.self::coreLess().'/common/mixins";');
            $parser->parseFile(dirname(__DIR__, 2).'/less/'.$file);
            $css = $parser->getCss();
        } catch (\Throwable $e) {
            $this->fail("less/$file does not compile under less.php: ".$e->getMessage());
        }

        $this->assertStringContainsString('.ExtensionManager-', $css, "less/$file compiled to nothing.");
    }

    protected static function coreLess(): string
    {
        return dirname((string) (new ReflectionClass(Application::class))->getFileName(), 3).'/less';
    }

    public static function stylesheets(): array
    {
        return ['admin.less' => ['admin.less']];
    }
}
