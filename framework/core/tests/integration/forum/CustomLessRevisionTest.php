<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class CustomLessRevisionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Compiling the full stylesheet (and its source map) needs more than
        // the default limit an isolated test process gets.
        ini_set('memory_limit', '512M');

        $this->config('debug', false);
    }

    private function forumCssRevision(): ?string
    {
        return $this->database()->table('asset_revisions')->where('file', 'forum.css')->value('revision');
    }

    private function forumCssHash(): string
    {
        return hash('crc32b', $this->app()->getContainer()->make('filesystem')->disk('flarum-assets')->get('forum.css'));
    }

    #[Test]
    public function saving_custom_less_does_not_record_a_revision_for_a_file_not_yet_written()
    {
        $this->send($this->request('GET', '/'));

        $revision = $this->forumCssRevision();

        $this->assertEquals($this->forumCssHash(), $revision);

        $response = $this->send($this->request('POST', '/api/settings', [
            'authenticatedAs' => 1,
            'json' => ['custom_less' => '.Test { color: red; }'],
        ]));

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals($revision, $this->forumCssRevision());

        $this->send($this->request('GET', '/'));

        $this->assertNotEquals($revision, $this->forumCssRevision());
        $this->assertEquals($this->forumCssHash(), $this->forumCssRevision());
    }

    #[Test]
    public function a_rejected_save_does_not_record_a_revision()
    {
        $this->setting('custom_less', '.Test { color: red; }');

        $this->send($this->request('GET', '/'));

        $revision = $this->forumCssRevision();
        $versioner = $this->app()->getContainer()->make(VersionerInterface::class);

        $response = $this->send($this->request('POST', '/api/settings', [
            'authenticatedAs' => 1,
            'json' => ['custom_less' => '.Test { color: @undefined; }'],
        ]));

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertEquals($revision, $this->forumCssRevision());
        $this->assertSame($versioner, $this->app()->getContainer()->make(VersionerInterface::class));
    }
}
