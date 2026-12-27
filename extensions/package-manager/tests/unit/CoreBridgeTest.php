<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Rollback;
use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Apply\Swapper;
use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Host\Opcache;
use Flarum\ExtensionManager\Host\PhpBinary;
use Flarum\ExtensionManager\Run\Reverted;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\SwapRecord;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Tests\Unreached;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\Fetcher;
use Flarum\ExtensionManager\Work\MigrationLedger;
use Flarum\ExtensionManager\Work\PlanFile;
use Flarum\ExtensionManager\Work\SavedManifests;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Flarum's nightly build already says 2.0.0, and so does the 2.0.0 release
 * it becomes. Moving a forum from one to the other moves flarum/core without
 * moving the version, so nothing puts the forum behind "Update Flarum" and
 * there is nothing to bridge. The bridge used to demand that migrate change
 * the recorded version, and undid every such update as a failure.
 */
final class CoreBridgeTest extends TestCase
{
    private string $dir;

    private ?Container $previous;

    private ?SettingsRepositoryInterface $settings = null;

    private bool $migrated;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-bridge-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/project/vendor/flarum/core/src/Foundation', 0775, true);
        mkdir($this->dir.'/work', 0775, true);
        $this->previous = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        Tree::delete($this->dir);
    }

    public function test_a_core_that_keeps_its_version_is_left_to_the_migrations_step(): void
    {
        $this->forum(recorded: '2.0.0', onDisk: '2.0.0');

        $this->assertStringContainsString('still records 2.0.0', $this->bridge());
    }

    public function test_a_core_with_a_new_version_is_still_bridged(): void
    {
        // Bridging runs `flarum migrate`, which this bare project cannot: the
        // attempt is what proves the new version was not waved through.
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('its database could not be');
        $this->bridge();
    }

    /** 2.1's migrate drops an extension whose files are away mid-swap from the enabled list. */
    public function test_a_failed_bridge_puts_the_enabled_extensions_back(): void
    {
        $this->settings = new MigrateDropsMissing(['extensions_enabled' => '["flarum-extension-manager","flarum-tags"]'], '["flarum-tags"]');
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');

        try {
            $this->bridge();

            throw new Unreached('the bridge cannot migrate this bare project');
        } catch (RuntimeException) {
        }

        $this->assertSame('["flarum-extension-manager","flarum-tags"]', $this->settings->get('extensions_enabled'));
    }

    public function test_a_failed_bridge_records_the_migrations_it_did_run_so_restore_reverses_them(): void
    {
        $this->settings = new MigrateDropsMissing(['extensions_enabled' => '[]'], null, function (): void {
            Container::getInstance()->make(ConnectionInterface::class)->table('migrations')->insert(['migration' => '2026_07_23_000000_add_email_bounce_to_users', 'extension' => null]);
        });
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');
        Container::getInstance()->instance(ExtensionManager::class, $this->createStub(ExtensionManager::class));

        try {
            $this->bridge();

            throw new Unreached('the bridge cannot migrate this bare project');
        } catch (RuntimeException) {
        }

        $this->assertSame([['migration' => '2026_07_23_000000_add_email_bounce_to_users', 'extension' => null]], (new MigrationLedger(EnglishTranslator::make(), $this->dir.'/work'))->ran());
    }

    /** The bridge's Restore moves the files back after registration, so it withdraws the entries first, as the swap did. */
    public function test_a_failed_bridge_withdraws_the_autoload_files_before_it_moves_core_back(): void
    {
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');
        $c = Container::getInstance();
        $c->instance(ExtensionManager::class, $this->createStub(ExtensionManager::class));
        $c->instance(\Flarum\Database\Migrator::class, new \Flarum\Database\Migrator(
            $this->createStub(\Flarum\Database\MigrationRepositoryInterface::class),
            $c->make(ConnectionInterface::class),
            new \Illuminate\Filesystem\Filesystem()
        ));
        @mkdir($this->dir.'/storage', 0775, true);
        @mkdir($this->dir.'/project/vendor/composer', 0775, true);
        \Flarum\ExtensionManager\Apply\Swapping::begin(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/storage', 'work');
        file_put_contents($this->dir.'/work/plan.json', json_encode(['changes' => [['op' => 'replace', 'package' => 'flarum/core', 'from' => '2.0.0-rc.8', 'to' => '2.0.0']]]));
        file_put_contents($this->dir.'/work/journal.jsonl', '');
        file_put_contents($this->dir.'/work/composer.lock.before', '{}');
        file_put_contents($this->dir.'/project/vendor/composer/autoload_files.php', "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n    '0123456789abcdef0123456789abcdef' => \$vendorDir . '/flarum/core/src/helpers.php',\n);\n");

        try {
            (new \ReflectionMethod($steps = $this->steps($this->dir.'/storage'), 'bridgeCore'))->invoke($steps);
            $this->fail('the bridge cannot migrate this bare project');
        } catch (Reverted) {
        }

        $this->assertStringNotContainsString('/flarum/core/', (string) file_get_contents($this->dir.'/project/vendor/composer/autoload_files.php'));
    }

    /**
     * Restore refuses when a migration the bridge ran has no down step, and
     * moves nothing. The marker stays `forward`, so neither the next request
     * nor a retried apply item puts the old core over the migrated database.
     */
    public function test_a_refused_restore_leaves_the_swap_marker_forward(): void
    {
        // A core migration with no down step: Restore must refuse to undo it.
        @mkdir($this->dir.'/project/vendor/flarum/core/migrations', 0775, true);
        file_put_contents($this->dir.'/project/vendor/flarum/core/migrations/2026_12_01_000000_irreversible.php', "<?php return ['up' => function () {}];\n");

        $this->settings = new MigrateDropsMissing(['extensions_enabled' => '[]'], null, function (): void {
            Container::getInstance()->make(ConnectionInterface::class)->table('migrations')->insert(['migration' => '2026_12_01_000000_irreversible', 'extension' => null]);
        });
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');
        $c = Container::getInstance();
        $c->instance(ExtensionManager::class, $this->createStub(ExtensionManager::class));
        $c->instance(\Flarum\Database\Migrator::class, new \Flarum\Database\Migrator(
            $this->createStub(\Flarum\Database\MigrationRepositoryInterface::class),
            $c->make(ConnectionInterface::class),
            new \Illuminate\Filesystem\Filesystem()
        ));

        // As swap() leaves things when it calls the bridge: marker forward, journal written.
        @mkdir($this->dir.'/storage', 0775, true);
        \Flarum\ExtensionManager\Apply\Swapping::begin(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/storage', 'work');
        file_put_contents($this->dir.'/work/journal.jsonl', '{"op":"replace","package":"flarum/core","step":"installed"}'."\n");

        try {
            (new \ReflectionMethod($steps = $this->steps($this->dir.'/storage'), 'bridgeCore'))->invoke($steps);
            $this->fail('expected the bridge to fail');
        } catch (RefusedException) {
        }

        $marker = \Flarum\ExtensionManager\Apply\Swapping::read($this->dir.'/project/vendor');
        $this->assertSame(\Flarum\ExtensionManager\Apply\Swapping::FORWARD, $marker['direction'] ?? null, 'Restore refused, but the marker tells the next request to put the old files back');
    }

    /**
     * Once the bridge has started, vendor/ and the database are the new version,
     * and the new composer.lock is the one that describes them: a failure keeps it.
     */
    public function test_a_failure_after_the_bridge_started_keeps_the_new_lock(): void
    {
        @mkdir($this->dir.'/project/vendor/flarum/core/migrations', 0775, true);
        file_put_contents($this->dir.'/project/vendor/flarum/core/migrations/2026_12_01_000000_irreversible.php', "<?php return ['up' => function () {}];\n");
        $this->settings = new MigrateDropsMissing(['extensions_enabled' => '[]'], null, function (): void {
            Container::getInstance()->make(ConnectionInterface::class)->table('migrations')->insert(['migration' => '2026_12_01_000000_irreversible', 'extension' => null]);
        });
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');
        $c = Container::getInstance();
        $c->instance(ExtensionManager::class, $this->createStub(ExtensionManager::class));
        $c->instance(\Flarum\Database\Migrator::class, new \Flarum\Database\Migrator(
            $this->createStub(\Flarum\Database\MigrationRepositoryInterface::class),
            $c->make(ConnectionInterface::class),
            new \Illuminate\Filesystem\Filesystem()
        ));
        @mkdir($this->dir.'/storage', 0775, true);
        \Flarum\ExtensionManager\Apply\Swapping::begin(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/storage', 'work');
        file_put_contents($this->dir.'/work/journal.jsonl', '{"op":"replace","package":"flarum/core","step":"installed"}'."\n");

        // The plan's manifests are live (vendor/ holds the new core); the old ones are saved.
        @mkdir($this->dir.'/project/vendor/composer', 0775, true);
        file_put_contents($this->dir.'/project/composer.lock', '{"new":"lock for 2.0.0"}');
        file_put_contents($this->dir.'/work/composer.lock.before', '{"old":"lock for 2.0.0-rc.8"}');

        // doItem('apply') is the real code; swap() is cut down to its bridge call, whose
        // failure SwapFinisher::finishOrPutBack() rethrows unchanged once the bridge started.
        $steps = $this->steps($this->dir.'/storage', SwapIsBridge::class);
        $run = \Flarum\ExtensionManager\Run\Run::fromArray(['id' => 'work', 'state' => 'running', 'phase' => 'apply', 'items' => ['swap'], 'index' => 0]);

        try {
            $steps->doItem('apply', 'swap', $run);
            $this->fail('expected the bridge to fail');
        } catch (RefusedException) {
        }

        $this->assertSame('{"new":"lock for 2.0.0"}', file_get_contents($this->dir.'/project/composer.lock'), 'vendor/ and the database are on 2.0.0, but the old lock was put back');
    }

    /** The next Start tidies up after a failed run; a bridge that started has no old lock to go back to. */
    public function test_the_next_start_after_a_failed_bridge_keeps_the_new_lock(): void
    {
        $this->test_a_failure_after_the_bridge_started_keeps_the_new_lock();

        // The lock was written in the plan phase, before StepRunner records the failure.
        touch($this->dir.'/project/composer.lock', time() - 600);
        $failed = Run::fromArray(['id' => 'work', 'state' => 'running', 'phase' => 'apply', 'items' => ['swap'], 'index' => 0])
            ->failed('refused', 'apply → swap', time(), 'refused', 'apply', 'swap');

        // RunStarter calls this before the next run.
        SavedManifests::afterFailedRun($failed, $this->dir.'/work', $this->dir.'/project');

        $this->assertSame('{"new":"lock for 2.0.0"}', file_get_contents($this->dir.'/project/composer.lock'));
    }

    /**
     * A reset asked for before the files move cannot complete while this worker
     * still uses the cache, which is bypassed until it does: every guarded
     * request would recompile every file for the whole swap. It is asked for as
     * the forum reopens, once the files are in place.
     */
    public function test_the_web_cache_reset_is_asked_for_as_the_forum_reopens_not_before_the_swap(): void
    {
        @mkdir($this->dir.'/storage', 0775, true);
        file_put_contents($this->dir.'/work/plan.json', json_encode(['changes' => [['op' => 'replace', 'package' => 'acme/widget', 'from' => '1.0.0', 'to' => '2.0.0']], 'sources' => []]));
        $steps = $this->steps($this->dir.'/storage', ResetTiming::class);

        (new \ReflectionMethod($steps, 'swap'))->invoke($steps);

        $this->assertFalse(ResetTiming::$pendingDuringSwap, 'the reset was asked for before the files moved');
        $this->assertTrue(Opcache::webResetPending($this->dir.'/storage'), 'the reset was never asked for');
    }

    private function forum(string $recorded, string $onDisk): void
    {
        file_put_contents(
            $this->dir.'/project/vendor/flarum/core/src/Foundation/Application.php',
            "<?php\n\nnamespace Flarum\\Foundation;\n\nclass Application\n{\n    public const VERSION = '$onDisk';\n}\n"
        );

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db = $capsule->getConnection();
        $db->getSchemaBuilder()->create('settings', function ($table): void {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
        $db->table('settings')->insert(['key' => 'version', 'value' => $recorded]);
        $db->getSchemaBuilder()->create('migrations', function ($table): void {
            $table->increments('id');
            $table->string('migration');
            $table->string('extension')->nullable();
        });

        $settings = $this->settings ??= new MigrateDropsMissing([]);

        foreach ($settings->all() as $key => $value) {
            $db->table('settings')->insert(['key' => $key, 'value' => $value]);
        }

        // Migrate runs right after the enabled list is read.
        if ($settings instanceof MigrateDropsMissing) {
            $db->setEventDispatcher(new \Illuminate\Events\Dispatcher());
            $db->listen(function ($query) use ($settings): void {
                if (in_array('extensions_enabled', $query->bindings, true) && ! isset($this->migrated)) {
                    $this->migrated = true;
                    $settings->afterMigrate === null ?: $settings->set('extensions_enabled', $settings->afterMigrate);
                    $settings->migrate === null ?: ($settings->migrate)();
                }
            });
        }

        $container = new Container();
        $container->instance(ConnectionInterface::class, $db);
        $container->instance(SettingsRepositoryInterface::class, $settings);
        Container::setInstance($container);
    }

    public function test_an_unreadable_plan_stops_the_run_instead_of_reading_as_empty(): void
    {
        // flarum/framework#5357: a plan.json truncated by a full disk read as an
        // empty plan, and the run finished "done" with nothing applied.
        @mkdir($this->dir.'/work', 0775, true);
        file_put_contents($this->dir.'/work/plan.json', '{"changes":[{"op":"replace","pack');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not be read');
        (new PlanFile(EnglishTranslator::make(), $this->dir.'/work'))->changes();
    }

    /** A run started from the CLI must not take over another run's unfinished put-back. */
    public function test_a_new_runs_swap_leaves_an_earlier_runs_unfinished_put_back_alone(): void
    {
        @mkdir($this->dir.'/storage', 0775, true);
        @mkdir($this->dir.'/project/vendor/composer', 0775, true);
        \Flarum\ExtensionManager\Apply\Swapping::begin(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/storage', 'r-failed', \Flarum\ExtensionManager\Apply\Swapping::BACK);

        file_put_contents($this->dir.'/work/plan.json', json_encode(['changes' => [['op' => 'replace', 'package' => 'acme/widget', 'from' => '1.0.0', 'to' => '2.0.0']], 'sources' => []]));
        $steps = $this->steps($this->dir.'/storage', RebuildSucceeds::class);

        try {
            (new \ReflectionMethod($steps, 'swap'))->invoke($steps);
        } catch (Reverted|RefusedException|RuntimeException) {
        }

        $this->assertSame('r-failed', \Flarum\ExtensionManager\Apply\Swapping::read($this->dir.'/project/vendor')['run'] ?? null, "the new run took down the earlier run's guard; its put-back is abandoned");
    }

    /** The command line's --resume reaches doItem() with no guard in the way, whatever phase the run had got to. */
    public function test_resuming_a_run_whose_undo_was_cut_off_goes_on_undoing_it(): void
    {
        foreach (['storage', 'project/vendor/composer', 'project/vendor/acme/widget', 'storage/extension-manager/trash/acme+widget@1.0.0'] as $dir) {
            @mkdir($this->dir.'/'.$dir, 0775, true);
        }
        file_put_contents($this->dir.'/project/vendor/acme/widget/file.txt', 'new');
        file_put_contents($this->dir.'/storage/extension-manager/trash/acme+widget@1.0.0/file.txt', 'old');
        $journal = new Journal(EnglishTranslator::make(), $this->dir.'/work/journal.jsonl');
        $journal->complete($journal->begin(['change' => ['op' => 'replace', 'package' => 'acme/widget', 'from' => '1.0.0', 'to' => '2.0.0'], 'trash' => 'acme+widget@1.0.0']));
        \Flarum\ExtensionManager\Apply\Swapping::begin(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/storage', 'work', \Flarum\ExtensionManager\Apply\Swapping::BACK);
        $run = Run::fromArray(['id' => 'work', 'state' => 'running', 'phase' => 'finalise', 'items' => ['migrations'], 'index' => 0]);
        $this->forum(recorded: '2.0.0', onDisk: '2.0.0');

        try {
            $this->steps($this->dir.'/storage', RebuildSucceeds::class)->doItem('finalise', 'migrations', $run);

            throw new Unreached('the run was carried on over half-moved packages');
        } catch (Reverted) {
        }

        $this->assertSame('old', file_get_contents($this->dir.'/project/vendor/acme/widget/file.txt'));
        $this->assertNull(\Flarum\ExtensionManager\Apply\Swapping::read($this->dir.'/project/vendor'));
    }

    private function bridge(): string
    {
        return (new \ReflectionMethod($steps = $this->steps(), 'bridgeCore'))->invoke($steps);
    }

    /** @param class-string<ComposerSteps> $class */
    private function steps(string $storage = '', string $class = ComposerSteps::class): ComposerSteps
    {
        $journal = new Journal(EnglishTranslator::make(), $this->dir.'/work/journal.jsonl');
        $php = new PhpBinary(EnglishTranslator::make(), PHP_BINARY, null, '', null, PHP_BINARY, 'cli', '');

        return new $class(
            EnglishTranslator::make(),
            $this->dir.'/project',
            $this->dir.'/work',
            (new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', __FILE__, $this->dir.'/home'))->withPhp($php),
            new Fetcher(EnglishTranslator::make(), new \GuzzleHttp\Client(), $this->dir.'/work/staging'),
            new Applier(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/work/staging', $this->dir.'/work/trash', $journal),
            $journal,
            new \GuzzleHttp\Client(),
            vendorPath: $this->dir.'/project/vendor',
            storagePath: $storage,
        );
    }
}

/** Settings in memory, and what 2.1's migrate does before it fails: see CoreBridgeTest::forum(). */
class MigrateDropsMissing implements SettingsRepositoryInterface
{
    /** @param \Closure():void|null $migrate */
    public function __construct(private array $values, public ?string $afterMigrate = null, public ?\Closure $migrate = null)
    {
    }

    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $keyLike): void
    {
        unset($this->values[$keyLike]);
    }
}

class SwapIsBridge extends ComposerSteps
{
    protected function swap(): string
    {
        return $this->bridgeCore();
    }
}

/** The swap with its finisher cut down to what it does in order: the swap, then reopening. */
class ResetTiming extends ComposerSteps
{
    public static ?bool $pendingDuringSwap = null;

    protected function finisher(): SwapFinisher
    {
        $vendor = $this->vendor();

        return new class($this->translator, new Swapper($this->translator, $this->applier, $vendor), $this->registrar(), new Rollback($this->translator, $vendor, $this->workDir.'/trash', $this->journal, $this->installPath, $this->workDir), SwapRecord::for($this->translator, $this->storagePath, $vendor, 'work'), $vendor, $this->workDir, $this->storagePath, fn () => $this->compiledCode()->drop()) extends SwapFinisher {
            public function finishOrPutBack(array $plan, ?\Closure $bridge = null): array
            {
                ResetTiming::$pendingDuringSwap = Opcache::webResetPending($this->storagePath);
                $this->reopen();

                return ['prunedFiles' => false, 'bridged' => null];
            }
        };
    }
}

/** A Registrar whose rebuild succeeds without Composer. */
class RebuildSucceeds extends ComposerSteps
{
    protected function registrar(): \Flarum\ExtensionManager\Work\Registrar
    {
        return new class($this->translator, $this->installPath, $this->workDir, $this->composer) extends \Flarum\ExtensionManager\Work\Registrar {
            public function rebuild(): void
            {
            }
        };
    }
}
