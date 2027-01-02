<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\database;

use Flarum\Group\Group;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class PostSourcePermissionMigrationTest extends TestCase
{
    public static function forums(): array
    {
        return [
            'turned on' => ['1', [Group::GUEST_ID]],
            'turned off again' => ['0', []],
            'turned off again, saved as an empty value' => ['', []],
            'never touched' => [null, []],
        ];
    }

    #[Test]
    #[DataProvider('forums')]
    public function forums_that_showed_sources_keep_showing_them_to_everyone(?string $setting, array $groups): void
    {
        $this->startWith($setting);
        $this->migrate('up');

        $this->assertSame($groups, $this->allowedGroups());
        $this->assertNull($this->storedSetting());
    }

    #[Test]
    public function a_grant_to_everyone_that_is_already_there_is_kept(): void
    {
        $this->startWith('1');
        $this->database()->table('group_permission')->insert(['permission' => 'viewPostSource', 'group_id' => Group::GUEST_ID]);
        $this->migrate('up');

        $this->assertSame([Group::GUEST_ID], $this->allowedGroups());
    }

    #[Test]
    public function rolling_back_turns_the_setting_on_only_where_everyone_saw_sources(): void
    {
        $this->startWith(null);
        $this->database()->table('group_permission')->insert(['permission' => 'viewPostSource', 'group_id' => Group::MODERATOR_ID]);
        $this->migrate('down');

        $this->assertNull($this->storedSetting());
        $this->assertSame([], $this->allowedGroups());

        $this->database()->table('group_permission')->insert(['permission' => 'viewPostSource', 'group_id' => Group::GUEST_ID]);
        $this->migrate('down');

        $this->assertSame('1', $this->storedSetting());
        $this->assertSame([], $this->allowedGroups());
    }

    protected function startWith(?string $setting): void
    {
        $this->app();

        $this->database()->table('group_permission')->where('permission', 'viewPostSource')->delete();
        $this->database()->table('settings')->where('key', 'show_post_source')->delete();

        if ($setting !== null) {
            $this->database()->table('settings')->insert(['key' => 'show_post_source', 'value' => $setting]);
        }
    }

    protected function migrate(string $direction): void
    {
        $migration = require __DIR__.'/../../../migrations/2026_12_26_000000_replace_show_post_source_setting_with_permission.php';
        $migration[$direction]($this->database()->getSchemaBuilder());
    }

    protected function allowedGroups(): array
    {
        return $this->database()->table('group_permission')->where('permission', 'viewPostSource')->pluck('group_id')->map(fn ($id): int => (int) $id)->all();
    }

    protected function storedSetting(): ?string
    {
        return $this->database()->table('settings')->where('key', 'show_post_source')->value('value');
    }
}
