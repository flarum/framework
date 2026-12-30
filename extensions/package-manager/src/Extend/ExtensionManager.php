<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Flarum\ExtensionManager\Host\HostCheck;
use Illuminate\Contracts\Container\Container;

/**
 * Adds to the Extension Manager from another extension. Wrap it in a
 * `Conditional`, as the Extension Manager can be missing:
 *
 *     (new Extend\Conditional())
 *         ->whenExtensionEnabled('flarum-extension-manager', fn () => [
 *             (new \Flarum\ExtensionManager\Extend\ExtensionManager())
 *                 ->hostCheck('acme-backups', BackupCheck::class)
 *                 ->afterUpdate('acme:purge-cdn')
 *                 ->category('acme-chat', tags: ['chat']),
 *         ]),
 */
class ExtensionManager implements ExtenderInterface
{
    /** @var array<string,class-string<HostCheck>> */
    protected array $hostChecks = [];

    /** @var list<string> */
    protected array $commands = [];

    /** @var array<string,array{q?:string,tags?:list<string>,type?:string}> */
    protected array $categories = [];

    /**
     * A row under "This host", which can also refuse to let anything be installed,
     * updated or removed.
     *
     * @param string $id unique, e.g. prefixed with your extension's
     * @param class-string<HostCheck> $class
     */
    public function hostCheck(string $id, string $class): self
    {
        $this->hostChecks[$id] = $class;

        return $this;
    }

    /**
     * A console command, registered with `Extend\Console`, to run once an update's
     * files, database and caches are in place, before the forum is checked.
     *
     * It starts on the new code, wherever migrations do, with nobody to answer its
     * questions, and at most once per update. If it fails, the run's log says so and the update stands. It
     * isn't run when an update is undone: listen for `Event\RunRolledBack` for that.
     *
     * @param string $command its name, without arguments
     */
    public function afterUpdate(string $command): self
    {
        $this->commands[] = $command;

        return $this;
    }

    /**
     * A category for Find extensions: what it adds to the search on Packagist. Its
     * tab is added in JavaScript, to `DiscoverTab.categoryItems()`, with the same id.
     *
     * @param string $query words to search for
     * @param list<string> $tags packages with any of these Composer keywords
     * @param string|null $type the Composer package type to search
     */
    public function category(string $id, string $query = '', array $tags = [], ?string $type = null): self
    {
        $this->categories[$id] = array_filter(['q' => $query, 'tags' => $tags, 'type' => $type]);

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend('flarum-extension-manager.host-checks', fn (array $checks): array => array_replace($checks, $this->hostChecks));
        $container->extend('flarum-extension-manager.after-update', fn (array $commands): array => array_values(array_unique([...$commands, ...$this->commands])));
        $container->extend('flarum-extension-manager.categories', fn (array $categories): array => array_replace($categories, $this->categories));
    }
}
