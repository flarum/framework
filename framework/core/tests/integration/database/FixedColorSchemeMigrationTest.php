<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\database;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class FixedColorSchemeMigrationTest extends TestCase
{
    public static function forums(): array
    {
        return [
            'fixed outside the Appearance page' => ['dark', '1', '0'],
            'fixed, with nothing saved' => ['dark', null, '0'],
            'fixed on the Appearance page' => ['light', '0', '0'],
            'following the system' => ['auto', '1', '1'],
            'following the system, with nothing saved' => ['auto', null, null],
        ];
    }

    #[Test]
    #[DataProvider('forums')]
    public function a_fixed_scheme_stays_fixed(string $scheme, ?string $before, ?string $after): void
    {
        $this->app();

        $settings = fn () => $this->database()->table('settings');

        $settings()->updateOrInsert(['key' => 'color_scheme'], ['value' => $scheme]);
        $settings()->where('key', 'allow_user_color_scheme')->delete();

        if ($before !== null) {
            $settings()->insert(['key' => 'allow_user_color_scheme', 'value' => $before]);
        }

        $migration = require __DIR__.'/../../../migrations/2026_12_23_000000_keep_forums_with_a_fixed_color_scheme_locked.php';
        $migration['up']($this->database()->getSchemaBuilder());

        $this->assertSame($after, $settings()->where('key', 'allow_user_color_scheme')->value('value'));
    }
}
