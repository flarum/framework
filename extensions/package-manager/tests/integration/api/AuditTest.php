<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Integration\Api;

use Flarum\Audit\AuditLog;
use Flarum\Audit\Testing\InteractsWithAuditLog;
use Flarum\ExtensionManager\Event\CopiesPruned;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunActors;
use Flarum\ExtensionManager\Run\RunAnnouncer;
use Flarum\ExtensionManager\Run\RunStarter;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Run\Stopping;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class AuditTest extends TestCase
{
    use InteractsWithAuditLog;
    use RetrievesAuthorizedUsers;

    /** @var array<string,string|null> what was in the shared forum's files before */
    private array $before = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAuditLog();
        $this->extension('flarum-audit', 'flarum-extension-manager');
        $this->prepareDatabase([User::class => [$this->normalUser()]]);

        $paths = $this->paths();
        (new Filesystem())->deleteDirectory(StorageDir::of($paths->storage));

        foreach (['composer.json', 'auth.json'] as $file) {
            $path = $paths->base.'/'.$file;
            $this->before[$path] = is_file($path) ? (string) file_get_contents($path) : null;
        }

        file_put_contents($paths->base.'/composer.json', '{"require":{}}');
    }

    protected function tearDown(): void
    {
        try {
            $files = new Filesystem();
            $files->deleteDirectory(StorageDir::of($this->paths()->storage));

            foreach ($this->before as $path => $content) {
                $files->delete([$path, $path.'.extension-manager-backup']);
                $content === null ?: file_put_contents($path, $content);
            }

            parent::tearDown();
        } finally {
            $this->tearDownAuditLog();
        }
    }

    /** The log says which host, never the credential or the account it is for. */
    #[Test]
    public function credentials_are_logged_without_what_they_are(): void
    {
        $this->configure(['action' => 'set-auth', 'kind' => 'http-basic', 'host' => 'repo.example.com', 'username' => 'ghp_accountname', 'secret' => 'hunter2']);
        $this->configure(['action' => 'remove-auth', 'kind' => 'http-basic', 'host' => 'repo.example.com']);

        $this->assertLogExists('extension_manager.credential_saved', ['kind' => 'http-basic', 'host' => 'repo.example.com']);
        $this->assertLogExists('extension_manager.credential_removed', ['kind' => 'http-basic', 'host' => 'repo.example.com']);
    }

    /** Only where it is: a private one can have its key anywhere in the URL, and moderators may read the log. */
    #[Test]
    public function repositories_are_logged_by_their_host(): void
    {
        $url = 'https://user:hunter2@repo.example.com/customer-7f3a91/packages';
        $this->configure(['action' => 'add-repository', 'type' => 'composer', 'url' => $url]);
        $this->configure(['action' => 'remove-repository', 'url' => $url]);
        $this->configure(['action' => 'add-repository', 'type' => 'vcs', 'url' => 'git@github.com:acme/secret-project.git']);
        $this->configure(['action' => 'add-repository', 'type' => 'path', 'url' => './packages/*']);
        $this->configure(['action' => 'add-repository', 'type' => 'vcs', 'url' => 'ssh://git@git_host.example.com:acme/one.git']);

        $this->assertLogExists('extension_manager.repository_added', ['type' => 'composer', 'host' => 'repo.example.com', 'local' => false]);
        $this->assertLogExists('extension_manager.repository_removed', ['host' => 'repo.example.com', 'local' => false]);
        $this->assertLogExists('extension_manager.repository_added', ['type' => 'vcs', 'host' => 'github.com', 'local' => false], 1, 1);
        $this->assertLogExists('extension_manager.repository_added', ['type' => 'path', 'host' => '', 'local' => true], 1, 2);
        $this->assertLogExists('extension_manager.repository_added', ['type' => 'vcs', 'host' => 'git_host.example.com', 'local' => false], 1, 3);
    }

    #[Test]
    public function only_a_stability_that_changes_is_logged(): void
    {
        $this->configure(['action' => 'set-stability', 'minimumStability' => 'beta', 'preferStable' => true]);
        $this->configure(['action' => 'set-stability', 'minimumStability' => 'beta', 'preferStable' => true]);

        $this->assertLogExists('extension_manager.stability_changed', ['minimum_stability' => 'beta', 'prefer_stable' => true]);
        $this->assertSame(1, AuditLog::query()->where('action', 'extension_manager.stability_changed')->count());
    }

    #[Test]
    public function the_retention_settings_and_a_prune_by_hand_are_logged(): void
    {
        $trash = fn (array $body): ResponseInterface => $this->send($this->request('POST', '/api/extension-manager/trash', ['authenticatedAs' => 1, 'json' => $body]));

        $trash(['action' => 'settings', 'keepDays' => 0, 'keepRuns' => 0]);
        $trash(['action' => 'prune']);
        $this->assertLogExists('extension_manager.retention_changed', ['keep_days' => 0, 'keep_runs' => 0]);
        $this->assertLogDoesntExist('extension_manager.copies_pruned');

        // Nothing younger than a day is pruned, so there is no real one to make here.
        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new CopiesPruned(1, 5, User::findOrFail(1)));
        $this->assertLogExists('extension_manager.copies_pruned', ['removed' => 1, 'freed' => 5]);
    }

    #[Test]
    public function a_refused_change_is_not_logged(): void
    {
        $this->configure(['action' => 'remove-auth', 'kind' => 'bearer', 'host' => 'nowhere.example.com'], 422);

        $this->assertLogDoesntExist('extension_manager.credential_removed');
    }

    /** Whoever's request happens to announce it: not their doing, and not their address. */
    #[Test]
    public function an_update_is_logged_as_the_admin_who_started_it(): void
    {
        $run = $this->start(['acme/one', 'acme/two'], 1);
        $this->assertLogExists('extension_manager.run_started', $this->about($run, ['acme/one', 'acme/two']), 1, 0, null);

        $this->store()->save($run->finished(time(), 'done'));
        $this->send($this->request('GET', '/api/users/2', ['authenticatedAs' => 2]));
        $this->announce();

        $this->assertLogExists('extension_manager.run_finished', $this->ending($run, ['acme/one', 'acme/two']) + ['changed' => 0, 'changes' => []], 1, 0, null);
    }

    #[Test]
    public function what_an_update_changed_is_logged_once(): void
    {
        $run = $this->start(['acme/one']);
        $change = new Change(Change::REPLACE, 'acme/one', '1.0.0', '1.1.0');
        file_put_contents($this->store()->dir().'/'.$run->id.'/plan.json', json_encode(['changes' => [$change->toArray()]]));

        $this->store()->save($run->finished(time(), 'done'));
        $this->announce();
        $this->announce();

        $this->assertLogExists('extension_manager.run_finished', $this->ending($run, ['acme/one']) + ['changed' => 1, 'changes' => [$change->toArray()]], null, 0, null);
        $this->assertSame(1, AuditLog::query()->where('action', 'extension_manager.run_finished')->count());
    }

    /** An error can quote anything, a repository's URL included: the log says where it stopped. */
    #[Test]
    public function a_failure_is_logged_without_its_error(): void
    {
        $run = $this->start(['acme/one']);
        $this->store()->save($run->failed('https://user:hunter2@repo.example.com said no', 'plan (planning)', time(), 'failed'));
        $this->announce();

        $this->assertLogExists('extension_manager.run_failed', $this->ending($run, ['acme/one']) + ['step' => 'plan (planning)'], null, 0, null);
    }

    #[Test]
    public function a_stop_is_logged_as_whoever_pressed_it(): void
    {
        $run = $this->start(['acme/one'], 2);

        $response = $this->send($this->request('POST', '/api/extension-manager/stop', ['authenticatedAs' => 1, 'json' => ['run' => $run->id]]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->announce();

        $this->assertLogExists('extension_manager.run_stopped', $this->ending($run, ['acme/one']), 1, 0, null);
        $this->assertSame('unknown', AuditLog::query()->where('action', 'extension_manager.run_stopped')->sole()->client);
        $this->assertLogDoesntExist('extension_manager.run_failed');
    }

    /** Asked for while a step was working: the step honours it, later and elsewhere. */
    #[Test]
    public function a_stop_honoured_by_another_process_keeps_who_asked_for_it(): void
    {
        $run = $this->start(['acme/one'], 2);
        $this->assertTrue(Stopping::request($this->store()->dir(), $run->id, 'admin', $this->paths()->base, 1));
        $this->app()->getContainer()->make(StepRunner::class)->step($run->id);
        $this->announce();

        $this->assertLogExists('extension_manager.run_stopped', $this->ending($run, ['acme/one']), 1, 0, null);
    }

    #[Test]
    public function an_undo_is_logged_as_whoever_pressed_it_and_an_automatic_one_as_who_started_it(): void
    {
        $byHand = $this->start(['acme/one'], 2);
        $this->store()->save($byHand->finished(time(), 'done'));
        $this->announce();
        (new RunActors($this->store()->dir().'/'.$byHand->id))->record(RunActors::UNDONE, 1);
        $this->store()->save($byHand->rolledBack(time(), 'undone'));
        $this->announce();

        $automatic = $this->start(['acme/two'], 2);
        $this->store()->save($automatic->revertedAfter('the site stopped answering', 'finalise → health', ['put back'], time()));
        $this->announce();

        $this->assertLogExists('extension_manager.run_rolled_back', $this->ending($byHand, ['acme/one']) + ['automatic' => false], 1, 0, null);
        $this->assertLogExists('extension_manager.run_rolled_back', $this->ending($automatic, ['acme/two']) + ['automatic' => true, 'step' => 'finalise → health'], 2, 1, null);
    }

    /** Whoever tried it did not undo anything, then or later. */
    #[Test]
    public function a_refused_undo_leaves_nobody_behind(): void
    {
        $run = $this->start(['acme/one']);
        $work = $this->store()->dir().'/'.$run->id;
        file_put_contents($work.'/composer.lock.before', '{}');
        file_put_contents($work.'/migrations.json', json_encode([['migration' => '2026_01_01_000000_one_way', 'extension' => null]]));
        mkdir($work.'/migrations/core', 0775, true);
        file_put_contents($work.'/migrations/core/2026_01_01_000000_one_way.php', "<?php return ['up' => fn () => null];");

        $response = $this->send($this->request('POST', '/api/extension-manager/rollback', ['authenticatedAs' => 1, 'json' => ['run' => $run->id]]));

        $this->assertStringContainsString('one_way', (string) $response->getBody());
        $this->assertFalse((new RunActors($work))->has(RunActors::UNDONE));
        $this->assertSame(Run::RUNNING, $this->store()->load($run->id)?->state);
    }

    /**
     * @param list<string> $packages
     * @return array<string,mixed>
     */
    private function about(Run $run, array $packages): array
    {
        return ['run' => $run->id, 'mode' => 'update', 'package' => $packages[0], 'others' => count($packages) - 1, 'packages' => $packages];
    }

    /**
     * @param list<string> $packages
     * @return array<string,mixed>
     */
    private function ending(Run $run, array $packages): array
    {
        return $this->about($run, $packages) + ['ended_at' => gmdate(DATE_ATOM, $this->store()->load($run->id)->movedAt)];
    }

    /** @param list<string> $packages */
    private function start(array $packages, ?int $actor = null): Run
    {
        $starter = $this->app()->getContainer()->make(RunStarter::class);

        return $starter->start($packages, 'update', [], $actor === null ? null : User::findOrFail($actor));
    }

    private function announce(): void
    {
        $this->app()->getContainer()->make(RunAnnouncer::class)->announceEnded();
    }

    private function store(): RunStore
    {
        $paths = $this->paths();

        return new RunStore($this->app()->getContainer()->make(TranslatorInterface::class), StorageDir::of($paths->storage).'/runs', $paths->vendor);
    }

    private function paths(): Paths
    {
        return $this->app()->getContainer()->make(Paths::class);
    }

    /** @param array<string,mixed> $body */
    private function configure(array $body, int $status = 200): ResponseInterface
    {
        $response = $this->send($this->request('POST', '/api/extension-manager/config', ['authenticatedAs' => 1, 'json' => $body]));
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        return $response;
    }
}
