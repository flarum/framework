<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Install\Console;

use Flarum\Foundation\Paths;
use Flarum\Install\Console\UserDataProvider;
use Flarum\Install\Installation;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class UserDataProviderTest extends TestCase
{
    #[DataProvider('blankPasswordProvider')]
    public function test_it_asks_again_when_the_admin_password_is_left_blank(string $blankAnswer)
    {
        $answers = [
            '',               // Base URL (default)
            'sqlite',         // Database driver
            'flarum.sqlite',  // Database name
            '',               // Prefix
            '',               // Admin username (default)
            $blankAnswer,     // Admin password
            'password1',      // Admin password, asked again
            'password1',      // Confirmation
            'admin@example.com',
            'Forum',
        ];

        $input = new ArrayInput([]);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, implode("\n", $answers)."\n");
        rewind($stream);
        $input->setStream($stream);
        $output = new BufferedOutput();

        $provider = new UserDataProvider($input, $output, new QuestionHelper());
        $provider->configure(new Installation(new Paths([
            'base' => __DIR__,
            'public' => __DIR__,
            'storage' => __DIR__,
        ])));

        $this->assertSame(1, substr_count($output->fetch(), 'Password must be at least 8 characters.'));
    }

    public static function blankPasswordProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace only' => ['        '],
        ];
    }
}
