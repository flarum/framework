<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\frontend;

use Flarum\Testing\integration\TestCase;
use Less_Tree_Quoted;
use PHPUnit\Framework\Attributes\Test;

class IsExtensionEnabledLessFunctionTest extends TestCase
{
    /**
     * extensions_enabled can list extensions this codebase doesn't have. A stylesheet that
     * believes one is enabled calls its mixins, and compiling fails.
     */
    #[Test]
    public function follows_the_extensions_this_process_boots_not_the_stored_setting(): void
    {
        $this->setting('extensions_enabled', json_encode(['flarum-tags']));

        $functions = $this->app()->getContainer()->make('flarum.frontend.custom_less_functions');

        $this->assertSame('false', $functions['is-extension-enabled'](new Less_Tree_Quoted('', 'flarum-tags'))->value);
    }
}
