<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Install;

use Flarum\Install\AdminUser;
use Flarum\Install\ValidationFailed;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AdminUserTest extends TestCase
{
    #[DataProvider('shortPasswordProvider')]
    public function test_it_rejects_a_password_shorter_than_eight_characters(string $password)
    {
        $this->expectException(ValidationFailed::class);
        $this->expectExceptionMessage('Password must be at least 8 characters.');

        new AdminUser('admin', $password, 'admin@example.com');
    }

    public static function shortPasswordProvider(): array
    {
        return [
            'empty' => [''],
            'seven characters' => ['1234567'],
        ];
    }

    public function test_it_accepts_a_password_of_eight_characters()
    {
        $user = new AdminUser('admin', '12345678', 'admin@example.com');

        $this->assertSame('admin', $user->getUsername());
    }
}
