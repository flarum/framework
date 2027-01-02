<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class CustomLessErrorTest extends TestCase
{
    private const string VALID = '.custom-marker { color: red; }';

    protected function setUp(): void
    {
        parent::setUp();

        // A full asset rebuild needs more than the default limit an isolated
        // test process gets.
        ini_set('memory_limit', '512M');

        // Debug mode recompiles on every page load, which hides whether a
        // rebuild was needed.
        $this->config('debug', false);
    }

    private function settings(): SettingsRepositoryInterface
    {
        return $this->app()->getContainer()->make(SettingsRepositoryInterface::class);
    }

    private function save(array $settings): int
    {
        return $this->send($this->request('POST', '/api/settings', [
            'authenticatedAs' => 1,
            'json' => $settings,
        ]))->getStatusCode();
    }

    private function rebuildUsesCustomLess(): bool
    {
        $this->settings()->set('assets_dirty.forum', 1);

        $this->assertEquals(200, $this->send($this->request('GET', '/'))->getStatusCode());
        $this->assertEmpty($this->settings()->get('assets_dirty.forum'), 'The page load should have rebuilt the assets.');

        $css = $this->app()->getContainer()->make('filesystem')->disk('flarum-assets')->get('forum.css');

        $this->assertNotEmpty($css);

        return str_contains($css, '.custom-marker');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLess(): iterable
    {
        yield 'evaluation error' => ['.custom-marker { color: @undefined; }'];
        yield 'syntax error' => ['.custom-marker { color: red;'];
        yield 'refused import' => ['@import "/not/allowed";'];
        // less.php lets these through as a DivisionByZeroError and a plain Exception.
        yield 'division by zero' => ['.custom-marker { width: (100% / 0); }'];
        yield 'ambiguous default()' => ['.m() when (default()) { a: b; } .m() when not (default()) { a: c; } .custom-marker { .m(); }'];
    }

    #[Test]
    #[DataProvider('invalidLess')]
    public function a_rejected_save_keeps_the_stored_custom_less_in_use(string $invalid)
    {
        $this->setting('custom_less', self::VALID);

        $this->assertEquals(422, $this->save(['custom_less' => $invalid]));
        $this->assertEquals(self::VALID, $this->settings()->get('custom_less'));
        $this->assertEmpty($this->settings()->get('custom_less_error'));
        $this->assertTrue($this->rebuildUsesCustomLess());
    }

    #[Test]
    #[DataProvider('invalidLess')]
    public function a_rejected_save_keeps_the_error_of_the_stored_custom_less(string $invalid)
    {
        $this->setting('custom_less', '.stored { color: @stored-undefined; }');
        $this->setting('custom_less_error', 'variable @stored-undefined is undefined');

        $this->assertEquals(422, $this->save(['custom_less' => $invalid]));
        $this->assertEquals('variable @stored-undefined is undefined', $this->settings()->get('custom_less_error'));
    }

    #[Test]
    public function a_successful_save_clears_the_error()
    {
        $this->setting('custom_less', '.stored { color: @stored-undefined; }');
        $this->setting('custom_less_error', 'variable @stored-undefined is undefined');

        $this->assertEquals(204, $this->save(['custom_less' => self::VALID]));
        $this->assertEmpty($this->settings()->get('custom_less_error'));
        $this->assertTrue($this->rebuildUsesCustomLess());
    }

    /**
     * An extension that provides a variable custom LESS uses can be disabled
     * and enabled again, with no save in between.
     */
    #[Test]
    public function custom_less_is_used_again_once_it_compiles()
    {
        $this->setting('custom_less', self::VALID);
        $this->setting('custom_less_error', 'variable @from-an-extension is undefined');

        $this->assertTrue($this->rebuildUsesCustomLess());
        $this->assertEmpty($this->settings()->get('custom_less_error'));
    }

    #[Test]
    #[DataProvider('invalidLess')]
    public function stored_custom_less_that_does_not_compile_is_left_out_and_reported(string $invalid)
    {
        $this->setting('custom_less', $invalid);

        $this->assertFalse($this->rebuildUsesCustomLess());
        $this->assertNotEmpty($this->settings()->get('custom_less_error'));
    }
}
