<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\user;

use Flarum\Testing\integration\TestCase;
use Flarum\User\UserValidator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;

class UserValidatorTest extends TestCase
{
    #[Test]
    public function rejects_a_username_ending_in_a_line_break()
    {
        $validator = $this->app()->getContainer()->make(UserValidator::class);

        $validator->assertValid(['username' => 'test']);

        $this->expectException(ValidationException::class);

        $validator->assertValid(['username' => "test\n"]);
    }
}
