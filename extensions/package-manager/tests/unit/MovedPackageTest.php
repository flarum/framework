<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\MovedPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MovedPackageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/mw-moved-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        Tree::delete($this->dir);
        parent::tearDown();
    }

    /** What each folder holds, "half" being one that a copy is deleting; the copy names it. */
    public static function layouts(): array
    {
        $replace = Change::REPLACE;

        return [
            'before the swap' => [$replace, ['vendor' => 'old', 'staged' => 'new'], 'old'],
            'between its two moves' => [$replace, ['trash' => 'old', 'staged' => 'new'], 'old'],
            'after the swap' => [$replace, ['trash' => 'old', 'vendor' => 'new'], 'new'],
            'after the swap, with an earlier put-back\'s leftover' => [$replace, ['trash' => 'old', 'vendor' => 'new', 'aside' => 'other'], 'new'],
            'put back' => [$replace, ['vendor' => 'old', 'aside' => 'new'], 'old'],
            'killed copying the old one out' => [$replace, ['vendor' => 'half', 'trash' => 'old', 'staged' => 'new'], 'old', 'trash', 'vendor'],
            'killed copying the new one in' => [$replace, ['trash' => 'old', 'staged' => 'half', 'vendor' => 'new'], 'new', 'vendor', 'staged'],
            'killed copying the new one in, by a beta' => [$replace, ['trash' => 'old', 'staged' => 'half', 'vendor' => 'new'], 'new', 'vendor', null],
            'killed copying the new one aside' => [$replace, ['trash' => 'old', 'vendor' => 'half', 'aside' => 'new'], 'new', 'aside', 'vendor'],
            'killed copying the old one back' => [$replace, ['trash' => 'half', 'vendor' => 'old', 'aside' => 'new'], 'old', 'vendor', 'trash'],
            'killed copying the old one back, by a beta' => [$replace, ['trash' => 'half', 'vendor' => 'old', 'aside' => 'new'], 'old', 'vendor', null],
            'killed copying the old one back, before the new one was ever in' => [$replace, ['trash' => 'half', 'vendor' => 'old', 'staged' => 'new'], 'old', 'vendor', 'trash'],
            'a marker left in the folder it names' => [$replace, ['vendor' => 'old', 'staged' => 'new'], 'old', 'vendor', 'vendor'],
            'to be added' => [Change::ADD, ['staged' => 'new'], 'old'],
            'added' => [Change::ADD, ['vendor' => 'new'], 'new'],
            'added, then taken out' => [Change::ADD, ['aside' => 'new'], 'old'],
            'to be removed' => [Change::REMOVE, ['vendor' => 'old', 'aside' => 'other'], 'old'],
            'removed' => [Change::REMOVE, ['trash' => 'old', 'aside' => 'other'], 'new'],
        ];
    }

    #[DataProvider('layouts')]
    public function test_each_version_is_found_wherever_a_run_has_left_it(string $op, array $holds, string $startedOn, ?string $marked = null, ?string $names = null): void
    {
        foreach ($holds as $place => $version) {
            $this->copy($place, $version);
        }

        if ($marked !== null) {
            file_put_contents($this->place($marked).'/'.Tree::COPIED, $names === null ? '' : '/seen/from/a/chroot'.Tree::source($this->place($names)));
        }

        $has = ['old' => $op !== Change::ADD, 'new' => $op !== Change::REMOVE];

        foreach (['old' => true, 'new' => false, $startedOn.' ' => null] as $version => $usesOld) {
            $version = trim($version);
            [$inUse, $other] = array_map($this->loads(...), $this->package($op, $usesOld)->filesFor('Acme\\Thing', []));
            $otherVersion = $version === 'old' ? 'new' : 'old';

            // The version of that set, else none; the other set's comes after every package's.
            $this->assertSame([$has[$version] ? $version : null, $has[$otherVersion] ? $otherVersion : null], [$inUse, $other], 'on the '.$version.' set'.($usesOld === null ? ', as started' : ''));
        }
    }

    /** Killed copying the new version in, then put back across filesystems again: that takes the marker away. */
    public function test_a_half_deleted_staged_copy_is_not_used_once_its_marker_is_gone(): void
    {
        $this->copy('trash', 'old');
        $this->copy('vendor', 'new');
        $this->copy('staged', 'half');
        $marker = $this->place('vendor').'/'.Tree::COPIED;
        file_put_contents($marker, Tree::source($this->place('staged')));
        $package = $this->package(Change::REPLACE, false);

        unlink($marker);
        rename($this->place('vendor'), $this->place('aside'));
        rename($this->place('trash'), $this->place('vendor'));

        $this->assertSame('new', $this->loads($package->filesFor('Acme\\Thing', [])[0]));
    }

    public function test_a_version_is_only_read_by_its_own_autoload_rules(): void
    {
        $this->copy('vendor', 'old');
        $this->copy('staged', 'new', 'lib');
        mkdir($this->place('staged').'/src');
        file_put_contents($this->place('staged').'/src/Thing.php', 'another class');

        $files = $this->package(Change::REPLACE, false)->filesFor('Acme\\Thing', [$this->place('vendor').'/src/Thing.php']);

        $this->assertSame('new', $this->loads($files[0]));
        $this->assertSame('old', $this->loads($files[1]));
    }

    private function package(string $op, ?bool $usesOld): MovedPackage
    {
        $change = new Change($op, 'acme/thing', $op === Change::ADD ? null : '1.0.0', $op === Change::REMOVE ? null : '2.0.0');

        return new MovedPackage($change, 'run', $this->place('vendor'), $this->place('staged'), $this->place('trash'), $usesOld);
    }

    private function place(string $place): string
    {
        return $this->dir.'/'.($place === 'aside' ? 'trash.rolledback' : $place);
    }

    private function copy(string $place, string $version, string $folder = 'src'): void
    {
        mkdir($this->place($place).'/'.$folder, 0775, true);
        file_put_contents($this->place($place).'/composer.json', json_encode(['autoload' => ['psr-4' => ['Acme\\' => $folder]]]));
        file_put_contents($this->place($place)."/$folder/Thing.php", $version);
    }

    /** @param list<string> $files */
    private function loads(array $files): ?string
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                return (string) file_get_contents($file);
            }
        }

        return null;
    }
}
