<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\integration\api;

use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\Foundation\Paths;
use Flarum\Testing\integration\TestCase;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;

class UpdatesTest extends TestCase
{
    /** @var list<string> */
    protected array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-extension-manager');
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            is_dir($path) ? (new Filesystem)->deleteDirectory($path) : @unlink($path);
        }

        parent::tearDown();
    }

    #[Test]
    public function it_names_what_is_out_of_date_and_leaves_out_the_rest(): void
    {
        $this->write($this->paths()->base.'/composer.lock', ['packages' => [
            ['name' => 'flarum/core', 'type' => 'library', 'version' => '2.1.0'],
            ['name' => 'flarum/extension-manager', 'type' => 'flarum-extension', 'version' => '2.1.0'],
        ]]);
        $this->write($this->paths()->storage.'/extension-manager/updates.json', [
            'checkedAt' => 1700000000,
            'updates' => [
                'flarum/core' => ['from' => '2.1.0', 'to' => '2.1.1'],
                'flarum/extension-manager' => ['from' => '2.1.0', 'to' => '2.1.1', 'core' => '^2.1.0', 'notes' => 'https://example.com'],
                'acme/not-installed' => ['from' => '1.0.0', 'to' => '1.1.0'],
            ],
            'uncheckable' => ['acme/private', 'acme/other'],
            'tracking' => [],
        ]);

        $this->assertSame([
            'available' => [
                ['package' => 'flarum/core', 'name' => 'flarum/core', 'from' => '2.1.0', 'to' => '2.1.1'],
                ['package' => 'flarum/extension-manager', 'name' => 'Extension Manager', 'from' => '2.1.0', 'to' => '2.1.1'],
            ],
            'checkedAt' => 1700000000,
            'uncheckable' => 2,
        ], $this->updates());
    }

    #[Test]
    public function an_update_of_flarum_says_what_composer_json_holds_back_and_has_to_reach_the_version_offered(): void
    {
        $base = $this->paths()->base;
        $this->write($base.'/composer.json', ['require' => ['flarum/core' => '^2.0', 'flarum/tags' => '2.1.1']]);
        $this->write($base.'/composer.lock', ['packages' => [
            ['name' => 'flarum/core', 'type' => 'library', 'version' => 'v2.1.1'],
            ['name' => 'flarum/tags', 'type' => 'flarum-extension', 'version' => 'v2.1.1', 'require' => ['flarum/core' => '^2.1.1']],
        ]]);
        $this->write($this->paths()->storage.'/extension-manager/updates.json', [
            'checkedAt' => time(),
            'updates' => ['flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2']],
        ]);
        $runs = $this->app()->getContainer()->make(RunStore::class);
        $this->written[] = $runs->dir();

        $preflight = $this->send($this->request('GET', '/api/extension-manager/core', ['authenticatedAs' => 1])->withQueryParams(['target' => 'v2.1.2']));
        $start = $this->send($this->request('POST', '/api/extension-manager/update', ['authenticatedAs' => 1, 'json' => ['packages' => ['flarum/core']]]));

        $this->assertSame([['package' => 'flarum/tags', 'constraint' => '2.1.1']], json_decode((string) $preflight->getBody(), true)['preflight']['heldBack']);
        $this->assertSame(200, $start->getStatusCode(), (string) $start->getBody());
        $this->assertSame('v2.1.2', json_decode((string) file_get_contents($runs->dir().'/'.$runs->latest()->id.'/requested.json'), true)['core']);
    }

    /** The dashboard is where an admin lands after an update was put back with the Extension Manager closed. */
    #[Test]
    public function it_finishes_an_undo_that_still_has_its_database_changes_to_take_back(): void
    {
        $runs = $this->app()->getContainer()->make(RunStore::class);
        $runs->save(new Run('undone', Run::ROLLBACK, startedAt: time(), movedAt: time()));
        $this->written[] = $runs->dir();

        $work = $runs->dir().'/undone';
        $this->write($work.'/migrations.json', []);
        touch($work.'/migrations.pending');

        $this->updates();

        $this->assertFileDoesNotExist($work.'/migrations.pending');
    }

    protected function updates(): array
    {
        $response = $this->send($this->request('GET', '/api/extension-manager/updates', ['authenticatedAs' => 1]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    protected function paths(): Paths
    {
        return $this->app()->getContainer()->make(Paths::class);
    }

    protected function write(string $path, array $contents): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname($path));
        file_put_contents($path, json_encode($contents));
        $this->written[] = $path;
    }
}
