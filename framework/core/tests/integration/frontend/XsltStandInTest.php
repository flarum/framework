<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\frontend;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class XsltStandInTest extends TestCase
{
    #[Test]
    public function browsers_without_xslt_get_a_stand_in_before_the_javascript_loads(): void
    {
        $body = $this->send($this->request('GET', '/'))->getBody()->getContents();

        $standIn = strpos($body, '<script>try{new XSLTProcessor}catch(e){window.XSLTProcessor=class{');
        $forumJs = strpos($body, '<script src=');

        $this->assertNotFalse($standIn);
        $this->assertNotFalse($forumJs);
        $this->assertLessThan($forumJs, $standIn);
        $this->assertStringNotContainsString('xslt-polyfill', $body);
    }
}
