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
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class UserDataProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Otherwise hidden questions run `stty -echo` on the terminal running the tests, and leave it off at end of input.
        QuestionHelper::disableStty();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(QuestionHelper::class, 'stty'))->setValue(null, true);

        parent::tearDown();
    }

    #[DataProvider('blankPasswordProvider')]
    public function test_it_asks_again_when_the_admin_password_is_left_blank(string $blankAnswer)
    {
        $output = $this->configure([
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
        ]);

        $this->assertSame(1, substr_count($output->fetch(), 'Password must be at least 8 characters.'));
    }

    public static function blankPasswordProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace only' => ['        '],
        ];
    }

    public function test_it_stops_asking_for_the_admin_password_when_input_runs_out()
    {
        $this->expectException(MissingInputException::class);

        $this->configure(['', 'sqlite', 'flarum.sqlite', '', '', 'short']);
    }

    private function configure(array $answers): BufferedOutput
    {
        // On Windows, hidden questions read the console through hiddeninput.exe, not the input stream.
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Hidden console input cannot be fed from a stream on Windows.');
        }

        $input = new ArrayInput([]);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, implode("\n", $answers)."\n");
        rewind($stream);
        $input->setStream($stream);
        $output = new BufferedOutput();

        (new UserDataProvider($input, $output, new QuestionHelper()))->configure(new Installation(new Paths([
            'base' => __DIR__,
            'public' => __DIR__,
            'storage' => __DIR__,
        ])));

        return $output;
    }
}
