<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

/*
 * SIGKILLs one scenario before every filesystem operation it makes, lets the
 * ways back in run (a visitor's request, the command line's --resume, the queue
 * failing its dead job, the admin page, the next Start), and checks what must hold each time.
 *
 * The kill points come from the code: this defines unlink(), rename() and the
 * rest in the Extension Manager's own namespaces, ahead of PHP's, and counts
 * the calls. An operation added later is covered without being listed here.
 *
 * argv: <dir> <scenario> [cross-device] [full] [nested]. Prints {"points": n, "broken": [...]}.
 * Scenarios: swap, swap-fails, swap-core, swap-core-fails, undo, undo-core.
 * cross-device: storage/ and vendor/ are on two filesystems, so packages are copied.
 * full: every kill point with every order of the queue's failure, not one in turn.
 * nested: the recovery is killed too, before each of its own operations (minutes).
 */

namespace Flarum\ExtensionManager\Tests\Kill;

use Flarum\Database\DatabaseMigrationRepository;
use Flarum\Database\Migrator;
use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Api\Controller\RollbackController;
use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Console\AfterUpdateCommand;
use Flarum\ExtensionManager\Host\HostChecks;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunActors;
use Flarum\ExtensionManager\Run\RunAnnouncer;
use Flarum\ExtensionManager\Run\RunStarter;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepJob;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Run\Steps;
use Flarum\ExtensionManager\Run\StepsFactory;
use Flarum\ExtensionManager\Run\Unfinished;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\Fetcher;
use Flarum\ExtensionManager\Work\FlarumCommand;
use Flarum\ExtensionManager\Work\PendingUndo;
use Flarum\ExtensionManager\Work\SavedManifests;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Filesystem\Filesystem;
use Laminas\Diactoros\ServerRequest;

class Kill
{
    public static int $done = 0;

    public static int $before = 0;

    public static bool $crossDevice = false;

    public static string $site = '';

    public static function tick(): void
    {
        if (++self::$done === self::$before) {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    /** storage/ and vendor/ on two filesystems: rename() refuses a directory between them. */
    public static function refuses(string $from, string $to): bool
    {
        $inVendor = fn (string $path): bool => str_starts_with($path, self::$site.'/vendor/');

        return self::$crossDevice && is_dir($from) && $inVendor($from) !== $inVendor($to);
    }
}

foreach (['Apply', 'Run', 'Work', 'Host'] as $namespace) {
    foreach (['unlink', 'rename', 'rmdir', 'mkdir', 'copy', 'file_put_contents', 'fwrite', 'touch', 'symlink'] as $function) {
        $refuse = $function === 'rename'
            ? 'if (\\'.Kill::class.'::refuses($a[0], $a[1])) { trigger_error("rename(): Invalid cross-device link", E_USER_WARNING); return false; }'
            : '';
        eval("namespace Flarum\\ExtensionManager\\$namespace; function $function(...\$a) { \\".Kill::class."::tick(); $refuse return \\$function(...\$a); }");
    }
}

// Nothing here cuts the power, and syncing each write is most of the running time.
eval('namespace Flarum\ExtensionManager\Run; function fsync($h) { return true; }');
eval('namespace Flarum\ExtensionManager\Apply; function fsync($h) { return true; }');

require is_file(__DIR__.'/../../vendor/autoload.php') ? __DIR__.'/../../vendor/autoload.php' : __DIR__.'/../../../../vendor/autoload.php';

/** Writes what Composer would: the record, and an autoloader describing exactly the lock's packages. */
class FakeComposer extends ComposerRunner
{
    public static bool $fails = false;

    public function inProcess(): bool
    {
        return false;
    }

    public function canSpawn(): bool
    {
        return true;
    }

    public function processes(): bool
    {
        return true;
    }

    public function run(array $args, int $timeout = 600): array
    {
        if (self::$fails && is_file(Kill::$site.'/vendor/acme/new/version')) {
            return ['code' => 1, 'output' => 'composer failed'];
        }

        // Composer runs from this vendor/ and calls functions its packages define.
        foreach (glob(Kill::$site.'/vendor/acme/*') ?: [] as $dir) {
            if (! in_array("$dir/src/helpers.php", (array) (include Kill::$site.'/vendor/composer/autoload_files.php'), true)) {
                return ['code' => 1, 'output' => "Call to undefined function in $dir"];
            }
        }

        if (! in_array('--dry-run', $args, true)) {
            autoloader(json_decode((string) file_get_contents(Kill::$site.'/composer.lock'), true)['packages']);
        }

        return ['code' => 0, 'output' => 'Nothing to install, update or remove'];
    }
}

/** Two extensions' commands, each noting that it was started. */
class SiteCommands extends FlarumCommand
{
    public function run(string $command, array $options = []): array
    {
        if ($command === 'extension-manager:after-update') {
            return ['code' => 0, 'output' => AfterUpdateCommand::ANSWER.'["acme:purge","acme:warm"]'];
        }

        file_put_contents(site('started'), "$command\n", FILE_APPEND);
        Kill::tick();

        return ['code' => 0, 'output' => ''];
    }
}

/** The run's real steps: only Composer, the network and `php flarum` are replaced. */
class SiteSteps extends ComposerSteps
{
    public static bool $migrateFails = false;

    protected function flarum(string $command, string $note): string
    {
        if ($command === 'migrate') {
            migrate(static::$migrateFails);
        }

        return $note;
    }

    protected function flarumCommand(): FlarumCommand
    {
        return new SiteCommands($this->translator, $this->installPath, $this->composer);
    }

    protected function clearCaches(): string
    {
        return '';
    }

    protected function codeCache(): string
    {
        return '';
    }
}

class SiteSettings implements SettingsRepositoryInterface
{
    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function all(): array
    {
        return $this->db->table('settings')->pluck('value', 'key')->all();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->db->table('settings')->where('key', $key)->value('value') ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        Kill::tick();
        $this->db->table('settings')->updateOrInsert(['key' => $key], ['value' => $value]);
    }

    public function delete(string $keyLike): void
    {
    }
}

const RUN = 'r20261202-000000-abcdef';

function site(string $path): string
{
    return Kill::$site.'/'.$path;
}

function write(string $path, string $content): void
{
    is_dir(dirname($path)) || mkdir(dirname($path), 0775, true);
    file_put_contents($path, $content);
}

function package(string $dir, string $name, string $version): void
{
    $file = $name === 'flarum/extension-manager' ? 'bootstrap/web-reset.php' : 'src/helpers.php';
    write("$dir/version", $version);
    write("$dir/composer.json", (string) json_encode(['name' => $name, 'autoload' => ['files' => [$file]]]));
    write("$dir/src/a.php", "<?php // $name $version");
    write("$dir/src/b.php", "<?php // $name $version");
    write("$dir/$file", '<?php');

    if ($name === 'flarum/core') {
        write("$dir/src/Foundation/Application.php", "<?php\nclass Application\n{\n    public const VERSION = '$version';\n}\n");

        if ($version === '2.0.0') {
            write("$dir/migrations/2026_12_01_000000_probe.php", "<?php return ['up' => fn (\$s) => \$s->create('probe', fn (\$t) => \$t->increments('id')), 'down' => fn (\$s) => \$s->drop('probe')];\n");
        }
    }
}

/** @param list<array{name:string, version:string}> $packages */
function autoloader(array $packages): void
{
    $entries = '';
    $versions = [];

    foreach ($packages as ['name' => $name, 'version' => $version]) {
        $file = $name === 'flarum/extension-manager' ? 'bootstrap/web-reset.php' : 'src/helpers.php';
        $entries .= "    '".md5("$name:$file")."' => \$vendorDir . '/$name/$file',\n";
        $versions[$name] = ['pretty_version' => $version];
    }

    foreach ([
        'autoload_files.php' => "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n$entries);\n",
        'installed.php' => '<?php return '.var_export(['versions' => $versions], true).';',
        'built-for.json' => (string) json_encode(array_column($packages, 'version', 'name')),
    ] as $name => $content) {
        Kill::tick();
        write(site("vendor/composer/$name.new"), $content);
        rename(site("vendor/composer/$name.new"), site("vendor/composer/$name"));
    }
}

function db(): ConnectionInterface
{
    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => site('db.sqlite'), 'synchronous' => 'off', 'journal_mode' => 'memory']);

    return $capsule->getConnection();
}

/** `php flarum migrate` on the files in vendor/: the new core's one migration, then the version. */
function migrate(bool $fails): void
{
    $core = coreOnDisk();
    $db = resolve(ConnectionInterface::class);

    if ($core === null) {
        return;
    }

    Kill::tick();

    if ($core === '2.0.0' && ! $db->getSchemaBuilder()->hasTable('probe')) {
        $db->getSchemaBuilder()->create('probe', fn ($t) => $t->increments('id'));
        $db->table('migrations')->insert(['migration' => '2026_12_01_000000_probe', 'extension' => null]);
    }

    Kill::tick();

    if ($fails) {
        throw new \RuntimeException('migrate failed');
    }

    $db->table('settings')->where('key', 'version')->update(['value' => $core]);
    Kill::tick();
}

function coreOnDisk(): ?string
{
    $version = @file_get_contents(site('vendor/flarum/core/version'));

    return $version === false ? null : $version;
}

function container(): StepRunner
{
    $t = EnglishTranslator::make();
    $c = new Container();
    Container::setInstance($c);
    $paths = new Paths(['base' => Kill::$site, 'public' => Kill::$site, 'storage' => site('storage'), 'vendor' => site('vendor')]);
    $store = new RunStore($t, site('storage/extension-manager/runs'), site('vendor'), Kill::$site);
    $db = db();

    $runner = new StepRunner($t, $store, new class($t, $paths) implements StepsFactory {
        public function __construct(private readonly TranslatorInterface $t, private readonly Paths $paths)
        {
        }

        public function for(string $runId): Steps
        {
            $work = site("storage/extension-manager/runs/$runId");
            $journal = new Journal($this->t, "$work/journal.jsonl");

            return new SiteSteps(
                $this->t,
                $this->paths->base,
                $work,
                new FakeComposer($this->t, $this->paths->base),
                new Fetcher($this->t, new \GuzzleHttp\Client(), "$work/staging"),
                new Applier($this->t, $this->paths->vendor, "$work/staging", site('storage/extension-manager/trash'), $journal),
                $journal,
                new \GuzzleHttp\Client(),
                vendorPath: $this->paths->vendor,
                storagePath: $this->paths->storage,
            );
        }
    }, fn (): int => time(), site('storage/extension-manager/locks'));

    $c->instance(TranslatorInterface::class, $t);
    $c->instance(Paths::class, $paths);
    $c->instance(RunStore::class, $store);
    $c->instance(StepRunner::class, $runner);
    $c->instance(ConnectionInterface::class, $db);
    $c->instance(SettingsRepositoryInterface::class, new SiteSettings($db));
    $c->instance(Migrator::class, new Migrator(new DatabaseMigrationRepository($db, 'migrations'), $db, new Filesystem()));
    $c->instance(ExtensionManager::class, (new \ReflectionClass(ExtensionManager::class))->newInstanceWithoutConstructor());
    $c->instance(Dispatcher::class, new \Illuminate\Bus\Dispatcher($c));

    return $runner;
}

/** A process of its own for each request or worker, as on a forum. Answers what it returned, or null when it was killed. */
function process(\Closure $work, int $killBefore = 0): mixed
{
    $answer = Kill::$site.'.answer';
    @unlink($answer);
    $pid = pcntl_fork();

    if ($pid === 0) {
        Kill::$done = 0;
        Kill::$before = $killBefore;

        try {
            $result = $work();
        } catch (\Throwable $e) {
            $result = ['threw' => get_class($e).': '.$e->getMessage().' at '.basename($e->getFile()).':'.$e->getLine()];
        }

        file_put_contents($answer, json_encode([$result, Kill::$done]));
        posix_kill(posix_getpid(), SIGKILL);   // no shutdown functions from the parent
    }

    pcntl_waitpid($pid, $status);

    return json_decode((string) @file_get_contents($answer), true);
}

/** Drives the run until it ends, as a queue worker or the admin page polling. */
function drive(): void
{
    $runner = container();

    for ($i = 0; $i < 40; $i++) {
        if ($runner->step(RUN)->isFinished()) {
            return;
        }
    }

    throw new \RuntimeException('the run never ended');
}

function undo(): void
{
    $runner = container();
    $announcer = new RunAnnouncer(resolve(RunStore::class), new \Illuminate\Events\Dispatcher(), new \Psr\Log\NullLogger());
    $starter = new RunStarter(resolve(TranslatorInterface::class), resolve(RunStore::class), $runner, resolve(Paths::class), $announcer, new HostChecks(resolve(TranslatorInterface::class), Container::getInstance(), []));
    $controller = new class(resolve(TranslatorInterface::class), resolve(RunStore::class), resolve(Paths::class), $starter) extends RollbackController {
        protected function composer(): ComposerRunner
        {
            return new FakeComposer($this->translator, $this->paths->base);
        }
    };
    $admin = new class extends User {
        public function assertAdmin(): void
        {
        }
    };

    $controller->handle(RequestUtil::withActor(new ServerRequest(), $admin));
}

function visit(): string
{
    return Unfinished::respond(site('vendor'), [], fn (array $marker): object => new class(EnglishTranslator::make(), site('vendor'), $marker['storage'], $marker['run']) extends Unfinished {
        protected function composer(string $base): ComposerRunner
        {
            return new FakeComposer($this->translator, $base);
        }

        protected function database(): ConnectionInterface
        {
            Kill::tick();

            return db();
        }

        protected function migrate(string $base): void
        {
            container();
            migrate(SiteSteps::$migrateFails);
        }
    });
}

/** @return array<string,string> */
function packages(bool $core, bool $new): array
{
    $v = $new ? '2.0.0' : '1.0.0';

    return ['acme/a' => $v, 'acme/b' => $v, 'flarum/extension-manager' => $v]
        + ['flarum/core' => $core ? $v : '1.0.0']
        + ($new ? ['acme/new' => '2.0.0'] : ['acme/gone' => '1.0.0'])
        + ['acme/still' => '1.0.0'];
}

function build(bool $core): void
{
    $lock = fn (array $packages): string => (string) json_encode(['packages' => array_map(fn ($n, $v): array => ['name' => $n, 'version' => $v], array_keys($packages), $packages)]);
    $old = packages($core, false);
    $new = packages($core, true);
    $work = site('storage/extension-manager/runs/'.RUN);
    $changes = [];

    foreach ($old as $name => $version) {
        package(site("vendor/$name"), $name, $version);
    }

    foreach ($new + $old as $name => $version) {
        if ($name === 'acme/still' || ($name === 'flarum/core' && ! $core)) {
            continue;
        }

        $changes[] = array_filter(['op' => ! isset($new[$name]) ? 'remove' : (isset($old[$name]) ? 'replace' : 'add'), 'package' => $name, 'from' => $old[$name] ?? null, 'to' => $new[$name] ?? null]);
        isset($new[$name]) && package("$work/staging/$name", $name, $version);
    }

    mkdir(site('storage/extension-manager/trash'), 0775, true);
    write(site('composer.json'), '{"require":{}}');
    write("$work/composer.json.before", '{"require":{}}');
    write("$work/composer.lock.before", $lock($old));
    write(site('composer.lock'), $lock($new));
    write("$work/plan.json", (string) json_encode(['changes' => $changes, 'sources' => [], 'manifests' => SavedManifests::hashes(Kill::$site)]));
    write(site('vendor/composer/installed.json'), (string) json_encode(['packages' => []]));
    autoloader(array_map(fn ($n, $v): array => ['name' => $n, 'version' => $v], array_keys($old), $old));

    touch(site('db.sqlite'));
    $db = db();
    $db->getSchemaBuilder()->create('settings', function ($t): void {
        $t->string('key')->primary();
        $t->text('value')->nullable();
    });
    $db->getSchemaBuilder()->create('migrations', function ($t): void {
        $t->increments('id');
        $t->string('migration');
        $t->string('extension')->nullable();
    });
    $db->table('settings')->insert([['key' => 'version', 'value' => '1.0.0'], ['key' => 'extensions_enabled', 'value' => '[]']]);
    $db->table('migrations')->insert(['migration' => 'from_before', 'extension' => null]);

    (new RunStore(EnglishTranslator::make(), site('storage/extension-manager/runs'), site('vendor')))
        ->save(Run::start(RUN, time())->enteredPhase('apply', time()));
}

/** @return array<string,string>|null each installed package's version, or null when one is not whole */
function installed(): ?array
{
    $found = [];

    foreach (glob(site('vendor/{acme,flarum}/*'), GLOB_BRACE) ?: [] as $dir) {
        $name = basename(dirname($dir)).'/'.basename($dir);
        $version = @file_get_contents("$dir/version");

        foreach ([$name === 'flarum/extension-manager' ? 'bootstrap/web-reset.php' : 'src/helpers.php', 'src/a.php', 'src/b.php'] as $file) {
            if (! is_file("$dir/$file")) {
                return null;
            }
        }

        if ($version === false) {
            return null;
        }

        $found[$name] = $version;
    }

    ksort($found);

    return $found;
}

/** @return 'old'|'new'|'mixed' */
function tree(bool $core): string
{
    $found = installed();

    foreach (['old' => false, 'new' => true] as $name => $new) {
        $want = packages($core, $new);
        ksort($want);

        if ($found === $want) {
            return $name;
        }
    }

    return 'mixed';
}

/**
 * What has to hold at the very moment of a kill, before anything recovers.
 *
 * @return list<string>
 */
function brokenNow(bool $core): array
{
    $broken = [];

    foreach ((array) (@include site('vendor/composer/autoload_files.php')) as $file) {
        if (! is_file($file)) {
            $broken[] = 'every request fails: the autoloader requires '.substr($file, strlen(Kill::$site) + 1);
        }
    }

    if (! Swapping::present(site('vendor'))) {
        $tree = tree($core);

        if ($tree === 'mixed') {
            $broken[] = 'the forum is open on a half-moved vendor/';
        } else {
            $built = json_decode((string) file_get_contents(site('vendor/composer/built-for.json')), true);
            $want = packages($core, $tree === 'new');
            ksort($built);
            ksort($want);
            $built === $want || $broken[] = "the forum is open on $tree packages with the other autoloader";

            $run = json_decode((string) file_get_contents(site('storage/extension-manager/runs/'.RUN.'.json')), true);
            $swapPending = $run['phase'] === 'apply' && ($run['items'][$run['index']] ?? null) === ComposerSteps::SWAP;
            $moved = is_file(site('storage/extension-manager/runs/'.RUN.'/journal.jsonl'));
            $moved && $tree === 'new' && $swapPending && $broken[] = 'the forum is open on new packages, but the run still has them to swap';
            $moved && $tree === 'old' && $run['state'] !== Run::ROLLBACK && $broken[] = "the forum is open on the packages put back, but the run reads {$run['state']}";
        }
    }

    return $broken;
}

/**
 * What has to hold once the ways back in have run.
 *
 * @return list<string>
 */
function brokenAfter(bool $core, bool $undo): array
{
    $broken = brokenNow($core);
    $tree = tree($core);
    $run = json_decode((string) file_get_contents(site('storage/extension-manager/runs/'.RUN.'.json')), true);
    $lock = array_column(json_decode((string) file_get_contents(site('composer.lock')), true)['packages'], 'version', 'name');
    $want = packages($core, $tree === 'new');
    ksort($lock);
    ksort($want);

    foreach (array_count_values((array) @file(site('started'), FILE_IGNORE_NEW_LINES)) as $command => $times) {
        $times > 1 && $broken[] = "$command was started $times times";
    }

    Swapping::present(site('vendor')) && $broken[] = 'the guard is still up';
    $lock === $want || $broken[] = "composer.lock does not describe the $tree packages";

    if ($tree === 'new' && $run['state'] !== Run::DONE) {
        $broken[] = "the new packages are in place but the run reads {$run['state']} at {$run['phase']}";
    }

    // Stopped before anything moved, a run may read as failed.
    $untouched = $run['state'] === Run::FAILED && ! is_file(site('storage/extension-manager/runs/'.RUN.'/journal.jsonl'));
    if ($tree === 'old' && $run['state'] !== Run::ROLLBACK && ! $untouched) {
        $broken[] = "the old packages are in place but the run reads {$run['state']} at {$run['phase']}";
    }

    // An undo that never started leaves the update as it was announced before it.
    $announced = json_decode((string) @file_get_contents(site('storage/extension-manager/runs/'.RunStore::ENDED)), true)['state'] ?? null;
    if ($announced !== $run['state'] && ! ($announced === null && $run['state'] === Run::DONE && $undo)) {
        $broken[] = "the run reads {$run['state']}, but ".($announced ?? 'nothing').' is announced';
    }

    if ($undo && $run['state'] === Run::ROLLBACK && ! (new RunActors(site('storage/extension-manager/runs/'.RUN)))->has(RunActors::UNDONE)) {
        $broken[] = 'the undo is announced as an automatic one';
    }

    if ($core) {
        $db = db();
        $probe = $db->getSchemaBuilder()->hasTable('probe');
        $version = $db->table('settings')->where('key', 'version')->value('value');
        $probe === ($tree === 'new') || $broken[] = "$tree core, but its migration is ".($probe ? 'still applied' : 'missing');
        $version === coreOnDisk() || $broken[] = "$tree core, but the database records $version";
    }

    return $broken;
}

/** Everything that can come along after a kill, in the order $queue says. */
function aftermath(string $queue, bool $updaterExpected): array
{
    $broken = [];
    // The queue hands the dead worker's job out again and Laravel fails it.
    $fail = fn () => process(function (): void {
        container();
        (new StepJob(RUN))->failed(new \RuntimeException('has been attempted too many times'));
    });
    $threw = function (string $who, mixed $answer) use (&$broken): void {
        isset($answer[0]['threw']) && $broken[] = "$who: ".$answer[0]['threw'];
    };

    $queue === 'queue first' && $threw('the queue', $fail());

    $queue === 'command line' && $threw('the command line', process(function (): void {
        container();
        resolve(RunStore::class)->load(RUN)->isFinished() || drive();
    }));

    for ($i = 0; $i < 4 && Swapping::present(site('vendor')); $i++) {
        $answer = process(fn () => visit());
        ($answer[0] ?? null) === Unfinished::STUCK && $broken[] = 'a visitor was told the update is stuck';
        $threw('a visit', $answer);
    }

    $queue === 'queue last' && $threw('the queue', $fail());

    // Core's files newer than the database: Flarum's own "Update Flarum" page.
    $updated = process(function () {
        container();

        if (coreOnDisk() !== resolve(SettingsRepositoryInterface::class)->get('version')) {
            migrate(false);

            return 'updated';
        }
    });
    ! $updaterExpected && ($updated[0] ?? null) === 'updated' && $broken[] = 'visitors got the "Update Flarum" page';

    SiteSteps::$migrateFails = false;
    $threw('the admin page', process(function (): void {
        container();
        $run = resolve(RunStore::class)->load(RUN);
        $run->isFinished() || drive();
        PendingUndo::finish(resolve(TranslatorInterface::class), resolve(RunStore::class)->load(RUN), resolve(Paths::class));
    }));

    // The next Start. The lock is as old as the plan that wrote it.
    $threw('the next start', process(function (): void {
        touch(site('composer.lock'), time() - 600);
        container();
        SavedManifests::afterFailedRun(resolve(RunStore::class)->load(RUN), site('storage/extension-manager/runs/'.RUN), Kill::$site);
    }));

    return $broken;
}

[, $dir, $scenario] = $argv;
Kill::$crossDevice = in_array('cross-device', $argv, true);
$nested = in_array('nested', $argv, true);
$full = $nested || in_array('full', $argv, true);
$core = str_contains($scenario, 'core');
$failing = str_contains($scenario, 'fails');
Kill::$site = $dir.'/site';

// Loaded once here, so each fork starts warm.
\Flarum\ExtensionManager\Apply\SwapFinisher::preload();

$restore = fn (string $from): string|false => exec('rm -rf '.escapeshellarg(Kill::$site).' && cp -Rp '.escapeshellarg($from).' '.escapeshellarg(Kill::$site));
mkdir(Kill::$site, 0775, true);
build($core);

$undo = str_starts_with($scenario, 'undo');

if ($undo && ($ran = process(fn () => drive())) && isset($ran[0]['threw'])) {
    exit(json_encode(['points' => 0, 'broken' => [$ran[0]['threw']]]));
}

$template = $dir.'/template';
rename(Kill::$site, $template);
FakeComposer::$fails = $failing && ! $core;

$work = $undo ? fn () => undo() : fn () => drive();
$broken = [];
$points = 0;

for ($n = 1;; $n++) {
    $finished = false;

    $queues = ['no queue', 'queue first', 'queue last', 'command line'];

    foreach ($full ? $queues : [$queues[$n % 4]] as $queue) {
        foreach ($nested && $queue === 'no queue' ? range(0, 400) : [0] as $m) {
            $restore($template);
            SiteSteps::$migrateFails = $failing && $core;
            $killed = process($work, $n);

            if ($killed !== null) {
                // Past the last operation: what it left uninterrupted has to hold too.
                $finished = true;
                isset($killed[0]['threw']) && $broken[] = 'not killed: '.$killed[0]['threw'];
                $ended = json_decode((string) file_get_contents(site('storage/extension-manager/runs/'.RUN.'.json')), true);
                $want = $undo || $failing ? Run::ROLLBACK : Run::DONE;
                $ended['state'] === $want || $broken[] = "not killed: the run ended {$ended['state']}, not $want: {$ended['error']}";
            }

            $now = brokenNow($core);

            if ($m > 0) {
                if (! Swapping::present(site('vendor'))) {
                    break;
                }

                $visit = process(fn () => visit(), $m);

                if ($visit !== null) {
                    break;   // past the visit's last operation
                }

                $now = array_merge($now, brokenNow($core));
            }

            foreach (array_merge($now, aftermath($queue, $failing), brokenAfter($core, $undo)) as $problem) {
                $broken[] = "killed before operation $n".($m > 0 ? ", the next visit before its operation $m" : '').", $queue: $problem";
            }

            $points++;
        }
    }

    if ($finished) {
        break;
    }
}

exec('rm -rf '.escapeshellarg($dir));
echo json_encode(['points' => $points, 'operations' => $n - 1, 'broken' => $broken]), "\n";
