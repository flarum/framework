<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\users;

use Flarum\Locale\LocaleManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class LocalePreferenceTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting('mail_driver', 'log');
    }

    private function prepareUser(mixed $locale = null): void
    {
        $this->prepareDatabase([
            User::class => [
                ['preferences' => json_encode(['locale' => $locale])] + $this->normalUser(),
            ],
        ]);
    }

    private function save(mixed $locale): void
    {
        $response = $this->send($this->request('PATCH', '/api/users/2', [
            'authenticatedAs' => 2,
            'json' => ['data' => ['attributes' => ['preferences' => ['locale' => $locale]]]],
        ]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public static function unusableLocales(): array
    {
        return [
            'invalid characters' => ['!!'],
            'a list' => [['en']],
            'a number' => [12],
            'longer than a file name' => [str_repeat('a', 300)],
        ];
    }

    #[Test]
    #[DataProvider('unusableLocales')]
    public function saving_a_locale_the_forum_does_not_have_clears_the_preference(mixed $locale): void
    {
        $this->prepareUser('en');

        $this->save($locale);

        $this->assertNull(json_decode(User::find(2)->getRawOriginal('preferences'), true)['locale']);
    }

    #[Test]
    public function saving_a_well_formed_locale_that_is_not_installed_clears_the_preference(): void
    {
        $this->prepareUser('en');

        $this->save('zz');

        $this->assertNull(User::find(2)->getPreference('locale'));
    }

    #[Test]
    public function an_installed_locale_is_saved(): void
    {
        $this->prepareUser();
        $this->app()->getContainer()->make(LocaleManager::class)->addLocale('de', 'Deutsch');

        $this->save('de');

        $this->assertEquals('de', User::find(2)->getPreference('locale'));
    }

    #[Test]
    #[DataProvider('unusableLocales')]
    public function an_unusable_locale_that_is_already_stored_is_ignored(mixed $locale): void
    {
        $this->prepareUser($locale);
        $this->app();

        $this->assertNull(User::find(2)->getPreference('locale'));

        $response = $this->send($this->request('GET', '/api/users/2', ['authenticatedAs' => 2]));
        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $response = $this->send($this->request('POST', '/api/forgot', [
            'authenticatedAs' => 1,
            'json' => ['email' => 'normal@machine.local'],
        ]));
        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function the_locale_of_a_disabled_language_pack_is_kept(): void
    {
        $this->prepareUser('de');

        // The frontend sends every preference back, not only the one that changed.
        $response = $this->send($this->request('PATCH', '/api/users/2', [
            'authenticatedAs' => 2,
            'json' => ['data' => ['attributes' => ['preferences' => ['locale' => 'de', 'discloseOnline' => false]]]],
        ]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('de', User::find(2)->getPreference('locale'));
        $this->assertFalse(User::find(2)->getPreference('discloseOnline'));
    }
}
