# Extension Manager

Update, install and remove Flarum extensions — and Flarum itself — on any host,
including shared hosting.

**Nothing is deleted, and every step is written down before it is taken.** An
interrupted update costs you progress, never your site.

---

Composer ships with the Extension Manager, so the host does not need it
installed. Where PHP may start a subprocess (`proc_open`), Composer runs in its
own process; where it may not, as on most shared hosting, it runs inside the web
request instead (see below). **Extension Manager → This host** says which.

## Security

If admin access is given to untrustworthy users, they can install malicious
extensions. Please be careful.

The **Libraries** category in **Find extensions** searches Packagist for packages
with the Composer type `flarum-library`. To offer installation, the library's
release must declare a `flarum/core` requirement compatible with the forum.
Use **Installed → Libraries** to see or update directly required Composer
libraries. Follow the library's own documentation for configuration and removal.

The core dashboard's **Tools → System Info** dialog and `php flarum info` list
installed packages of type `flarum-library`.

This extension is optional and can be removed for those who prefer to manage
installs and updates through the command line.

## What it does

**Updates extensions.** One at a time, or everything with a newer version in one
resolve — which matters, because two extensions can each have an update and
still be uninstallable side by side. Asking about them together is the only way
to find that out before anything moves.

**Installs new ones.** Search for extensions from the admin page, and every result
says whether it has a release that works with **the Flarum you are actually
running** — before you press anything, rather than as a constraint error at the
end of a long wait.

**Removes them.** The same operation as any other, so the files go to the trash
rather than being deleted, and an uninstall is as reversible as an update. Your
settings and any data the extension stored are left alone: reinstalling puts you
back exactly where you were.

**Updates Flarum itself** — and first tells you, per extension and by name, which
of yours have a release that works with the version you are moving to. Anything
that would block the upgrade is listed at the top, and the button stays disabled
until it is resolved. Extensions that need to move are updated in the same
resolve as core, because updating core alone leaves Composer refusing.

**Tells you what your host will allow, before you press anything.** Memory,
execution limit, whether Composer can be run at all, whether PHP will even notice
the new files, and how much disk is free — each with what it *means*, not just
what it is.

**Checks for newer versions** on a schedule, and puts a count on the dashboard.
The wording is deliberate: it says a newer version *exists*, never that an update
*is available*. Only a real resolve knows the second, and a badge that overstates
itself is one people learn to ignore.

**Finishes the job.** Moving the files is the easy half. After a change lands,
it registers it with Composer, runs any migrations it brought, publishes
its assets, clears the caches and rebuilds the post formatter, waits for PHP to
re-read the new files, and then asks the site whether it is still answering. Only
then does it say the update is done.

That last pair matters more than it sounds. A tool that reports success the
moment Composer exits is reporting on a site that may still be executing the
previous version of the files for up to a minute — and if the update broke
something, nobody finds out from the tool.

**Survives being run as root.** `php flarum …` typed as root writes root-owned
files into `storage/` that the web user can never replace — removing a file needs
write permission on its *directory*, and that is root's too. The formatter cache
is the usual casualty: posts stop rendering site-wide while `/` carries on
answering 200, so nobody notices for hours. The Extension Manager ships a guard for the
console entry that ends the whole class of it — see below.

## After the files land

| | what follows |
|---|---|
| install an extension | everything below, and core migrates and publishes assets when you *enable* it |
| update an extension | migrations, assets, caches, formatter, code cache, other extensions' commands, health check |
| update Flarum itself | all of the above |
| PHP's compiled-code cache | waited for, then cleared |
| is the site still up afterwards | checked, and rolled back if not |

An update to an already-enabled extension that ships a new migration or new JS
is finished the same way as a core update, so the schema never lags the code and
the browser never keeps serving the old assets.

## Hosts without proc_open: "Runs without separate processes"

When the website's PHP cannot start another program (`proc_open` in `disable_functions`, or no command-line PHP to start), the Extension Manager runs Composer inside the web request. That is safe here because Composer never touches `vendor/`: it only works out the new `composer.lock`, and the Extension Manager downloads and swaps the packages itself, journalled, exactly as it does everywhere else. The limits:

- Composer shares the request's memory and time. The Extension Manager lifts both while Composer runs where the host allows, and puts them back afterwards.
- The first update on a cold Composer cache is slow. Measured on a forum with 346 packages and 22 private GitHub repositories: about 145 seconds cold, 27 warm. If the host or the web server cuts the request short, nothing is changed: composer.json and composer.lock are put back, and the next poll of the Extension Manager page tries again (up to six times), each time with more of Composer's cache already downloaded.
- Git cannot run, so a Git source Composer would need git for is refused before anything changes, with the fix named: add a GitHub token under **Sources** so Composer reads the repository through GitHub's API, or serve the package from a Composer repository. Repositories marked `"no-api": true` always need git.
- Migrations, asset publishing, cache clearing and other extensions' commands run through Flarum's own console inside a fresh request after the swap, once PHP's compiled-code cache has let go of the old files. A queue worker leaves those steps to the admin page, so keep it open until the update finishes.

## Troubleshooting: the Extension Manager says it can't run Composer in its own process

Open **Extension Manager → This host**. It names what is in the way, and what to change. None of these stop updates any more; fixing them moves Composer back into its own process.

**proc_open is disabled.** The website's PHP lists `proc_open` in `disable_functions`, so it cannot start any other program. Ask your host to remove it for this site. The row names the php.ini the setting comes from.

**No command-line PHP was found.** Composer runs under PHP's command-line program, and the Extension Manager looks for the one that matches the PHP your site runs on. The usual reason it cannot find one on a hosting panel is `open_basedir`: the website's PHP is only allowed to look inside your site's own folders, so the command-line PHP is invisible to it even though it is installed. The Extension Manager tries the likely paths anyway, and when none answers it shows the path open_basedir hid and the fix for your panel:

- **Plesk:** Websites & Domains → your domain → PHP Settings → `open_basedir`. Add `:/opt/plesk/php/8.5/bin/` to the end of the value (use the version your site runs), save, and reload the This host tab.
- **cPanel:** MultiPHP INI Editor → choose the domain → `open_basedir`. Add `:/opt/cpanel/ea-php85/root/usr/bin/` (your version), save, and reload. Some cPanel hosts only let support change it.
- **Anything else:** add the directory to `open_basedir` in the site's php.ini or PHP-FPM pool (`php_admin_value[open_basedir]`) and restart PHP-FPM.

If you know where the command-line PHP is, you can also enter its full path under **Command-line PHP path** on the same tab. The Extension Manager runs it before saving and refuses anything that is not the command-line PHP, such as `php-fpm`.

**A command-line PHP was found but fails to run.** The row shows the error it printed, often a PHP extension that fails to load. Ask your host, with that error.

Testing over SSH does not settle any of this. The PHP you run over SSH is configured separately from the PHP that runs your website, so `proc_open` and `open_basedir` can be fine there and still block the site.

## How it works

### Every package is swapped together, with the forum closed for a few seconds

Everything is downloaded and checked first, beside the forum. Then all of the
update's packages go in at once:

```
vendor/<pkg>   →  trash/<pkg>@<version>     the old one is kept
staging/<pkg>  →  vendor/<pkg>              the new one arrives
```

Each move is a `rename()` where the folders share a filesystem, and a checked
copy where they do not. Until every package and Composer's own records agree,
visitors get a "back in a few seconds" page (a 503) instead of a forum that is
half one version and half the other.

**If the host stops PHP in the middle**, the next request finishes the swap, or
puts everything back when it cannot be finished. Nobody has to do anything.

**If neither works**, because a folder is not writable or the disk is full, the
forum stays closed and the page says what to do. Put the cause right and load
any page: it is tried again a minute after the last attempt. As a last resort,
delete `vendor/`, then run `composer install` and `php flarum migrate`.

```bash
php flarum extension-manager:status   # is an update running? 0 no, 1 yes, 2 stopped mid-swap, 3 stuck
```

Run that before touching `vendor/` by hand or from a deploy script.

**Stop** is offered until the files start to go in. It puts `composer.json` and
`composer.lock` back as they were.

### The journal is written before the act, and flushed to disk

A crash therefore leaves evidence of an *intention*, which is recoverable. A
journal written afterwards would leave a changed tree with no record of what
changed, which is not. Rollback replays it backwards, and its cost is
proportional to what changed rather than to the size of your `vendor/` — so it
works on a host with a disk quota where copying the tree would not.

### The trash is tidied, never what a rollback needs

Only the latest update can be rolled back, so the copies its journal names are
never removed. Neither is anything belonging to an update still in progress,
the most recent finished one, or anything that changed in the last day. Older
copies are kept for the last day or the last 2 updates, whichever keeps more
(both are settings on the **This host** tab; 0 and 0 keeps only what is never
removed). An update that changed nothing does not count. What falls outside that is
removed after every update and nightly: copies only an older update refers to,
the `.rolledback` versions a rollback moved aside, and anything no update
refers to at all. Each update's summary is kept; its journal and staging go
with its copies.

```bash
php flarum extension-manager:prune --dry-run   # what would go, and how much room it frees
php flarum extension-manager:prune
```

The removal never follows a symlink and refuses any path that is not directly
inside the trash.

### Nothing loops

One request does exactly one unit of work and returns. Progress is a function of
how many times something calls the step endpoint — the admin page polling, a cron
tick, or a queue worker, interchangeably, and any of them can pick up a run
another started. A host that cuts every request at thirty seconds can therefore
finish an update that takes ten minutes, which no amount of making the update
faster would have achieved.

If you have a queue worker, it carries the work on when you close the tab. If you
do not, the page does it. **The queue is never what makes an update work** — that
distinction is the whole design.

## What it deliberately does not do

**It will not touch an extension installed from a local path.** If
`vendor/you/thing` is a symlink into a checkout on the server — how extension
developers work — replacing it would leave your forum running a downloaded copy
while you carry on editing a directory nothing reads. Those are labelled *local
checkout* and offered no buttons.

**It does not install or update a package that has no download:** one on a git
host Composer does not know, a metapackage without a download, or one from a
path repository. The run stops while it is still planning, changes nothing, and
prints the commands to run on the command line instead: for an update or a
removal, Composer's, then `php flarum migrate`, `php flarum assets:publish` and
`php flarum cache:clear`. Since nothing changed, it offers nothing to undo. An
author on another git host can avoid this by declaring a `dist` in the package's
`composer.json`.

**It does not flip symlinks between prepared slots.** This was planned, and
measurement killed it: `opcache.revalidate_path` is off by default, so PHP
resolves a symlink once and caches the result, and `realpath_cache_ttl` holds the
old target for two minutes more. A slot flip is atomic on disk and invisible to
PHP — it would trade a microsecond where a package is missing for minutes of
quietly serving the old code. Replacing a directory keeps the path constant, so
the ordinary timestamp check picks it up in seconds.

**It does not delete your data when you remove an extension.** Tables and
settings stay. It is the reversible choice.

## Extending it

Other extensions can add to the Extension Manager with its extender, in a
`Conditional`, as it may not be there. An older Extension Manager doesn't have the
extender, so add `"flarum/extension-manager": "<2.1.1"` to `conflict` in your
`composer.json`.

```php
(new Extend\Conditional())
    ->whenExtensionEnabled('flarum-extension-manager', fn () => [
        (new \Flarum\ExtensionManager\Extend\ExtensionManager())
            ->hostCheck('acme-backups', BackupCheck::class)
            ->afterUpdate('acme:purge-cdn')
            ->category('acme-chat', tags: ['chat', 'messages']),
    ]),
```

**`hostCheck()`** adds a row under **This host**. The class implements
`Host\HostCheck` and is built by the container:

```php
class BackupCheck implements HostCheck
{
    public function __construct(protected Backups $backups, protected TranslatorInterface $translator)
    {
    }

    public function check(): HostCheckResult
    {
        return $this->backups->isRecent()
            ? HostCheckResult::ok($this->translator->trans('acme-backups.admin.recent'), $this->translator->trans('acme-backups.admin.recent_why'))
            : HostCheckResult::refuse($this->translator->trans('acme-backups.admin.old'), $this->translator->trans('acme-backups.admin.old_why'));
    }
}
```

`ok()` and `warning()` only show a row. `refuse()` also stops anything from being
installed, updated or removed, and gives its reason to whoever tries, on the
command line too. It is asked each time the page loads and before every update,
and the page waits for it: keep it quick, and cache what isn't. An update already
started isn't checked again, and Undo is never refused. A check that throws is
shown as a warning and refuses nothing.

**`afterUpdate()`** runs a console command, registered with `Extend\Console`,
after every install, update and removal: once the files, database and caches are
in place, and before the forum is checked. Give its name, without arguments. It
starts on the new code, isn't asked anything, and is started at most once per
update, so one the host cuts off isn't tried again. After ten minutes it is
stopped. If it fails, the update's log says so and the update stands. On a host
that can't start separate processes and never re-reads changed PHP files, it can
still get the old code, as migrations can. It isn't run when an update is undone;
listen for `Event\RunRolledBack` for that. The other events in
`Flarum\ExtensionManager\Event` say when a run starts, finishes, fails or is
stopped.

**`category()`** tells the server what a category in **Find extensions** adds to
the search. Use a build newer than Extension Manager 2.1.1 to pass the `type:` argument.
Pass `type: 'flarum-library'` for a library category. Add its tab in JavaScript
with the same id. The category can supply its own `hint` and `empty` messages:

```js
extend('ext:flarum/extension-manager/admin/components/DiscoverTab', 'categoryItems', (items) => {
  items.add('acme-chat', { id: 'acme-chat', label: app.translator.trans('acme-chat.admin.category') });
});
```

The categories another extension adds are searched on Packagist. Everything but
those and libraries is searched on flarum.org first, which also has the names,
icons and authors (with a mark for experienced developers), and on Packagist when
flarum.org cannot be reached or finds nothing. Neither is told which forum is asking. The admin's browser loads the
icons from flarum.org.

The search (`Discover\Packagist`; extend `Discover\Catalogue`
and its `searchFrom()` to keep flarum.org), the check for newer versions
(`Work\UpdateCheck`) and the report on the host (`Host\Capability`) come from the
container, so a subclass can take their place with `$this->container->bind()` in a
service provider. List `flarum/extension-manager` under `optional-dependencies` in
your `composer.json`, so that yours is loaded after it. The other classes read the
saved check with `UpdateCheck::cached()`, so override that one to offer different
versions.

How an update is planned, downloaded and swapped in is not open to other
extensions: undoing it depends on every step.
## Tests

```bash
composer test:unit
composer test:setup && composer test:integration
```

The unit suite that matters is `CrashRecoveryTest`. It runs a real apply in a
subprocess and **SIGKILLs it at every step in the sequence** (before anything is
touched, after the old version is stashed but before the new one lands, after it
lands but before the journal records it, and after the record is complete),
then rolls back and asserts the tree is byte-for-byte what it was. A thrown
exception would be a weaker test: it unwinds the stack and runs destructors,
which a host killing an overrunning request does not.

`ResumabilityTest` kills at *random* points, repeatedly, until a run completes,
a better model of a real host, where the cut lands wherever the clock happens to
be. One case kills in the single gap that matters, between doing an item and
recording it; that item is redone on resume, and the test asserts the repeat
rather than pretending it cannot happen.

