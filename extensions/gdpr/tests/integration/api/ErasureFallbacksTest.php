<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Locale\LocaleManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class ErasureFallbacksTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const string PASSWORD = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');

        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);
    }

    private function prepareUsers(array $subject = [], array $others = []): void
    {
        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 5, 'username' => 'user5', 'password' => self::PASSWORD, 'email' => 'user5@machine.local', 'is_email_confirmed' => 1, ...$subject],
                ...$others,
            ],
            'gdpr_erasure' => [
                ['id' => 7, 'user_id' => 5, 'status' => 'user_confirmed', 'created_at' => Carbon::now()->subDays(40), 'user_confirmed_at' => Carbon::now()->subDays(40)],
            ],
        ]);
    }

    private function process(string $mode): ResponseInterface
    {
        return $this->send($this->request('PATCH', '/api/user-erasure-requests/7', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['attributes' => ['processedMode' => $mode]]],
        ]));
    }

    private function adminDelete(string $mode): ResponseInterface
    {
        return $this->send($this->request('DELETE', '/api/users/5', [
            'authenticatedAs' => 1,
            'json' => ['gdprMode' => $mode],
        ]));
    }

    public static function unusableLocales(): array
    {
        return [
            'invalid characters' => ['!!'],
            'a list' => [['en']],
            'a number' => [12],
            'not installed' => ['zz'],
            'longer than a file name' => [str_repeat('a', 300)],
        ];
    }

    #[Test]
    #[DataProvider('unusableLocales')]
    public function a_deletion_falls_back_to_the_default_locale(mixed $locale): void
    {
        $this->prepareUsers(['preferences' => json_encode(['locale' => $locale])]);

        $mailLocales = $this->captureMailLocales();
        $response = $this->adminDelete(ErasureRequest::MODE_DELETION);

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(User::find(5));
        $this->assertEquals(['en'], $mailLocales->all());
    }

    #[Test]
    public function the_locale_is_restored_after_confirming_in_the_members_locale(): void
    {
        $this->prepareUsers(['preferences' => json_encode(['locale' => 'de'])]);

        $locales = $this->app()->getContainer()->make(LocaleManager::class);
        $locales->addLocale('de', 'Deutsch');
        $locales->setLocale('fr');

        $mailLocales = $this->captureMailLocales();
        $response = $this->adminDelete(ErasureRequest::MODE_DELETION);

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(['de'], $mailLocales->all());
        $this->assertEquals('fr', $locales->getLocale());
    }

    #[Test]
    public function the_locale_is_restored_after_a_confirmation_that_waits_for_an_outer_transaction(): void
    {
        $this->prepareUsers(['preferences' => json_encode(['locale' => 'de'])]);

        $locales = $this->app()->getContainer()->make(LocaleManager::class);
        $locales->addLocale('de', 'Deutsch');
        $locales->setLocale('fr');

        $mailLocales = $this->captureMailLocales();

        $this->database()->transaction(function () use ($locales, $mailLocales): void {
            $this->assertEquals(204, $this->adminDelete(ErasureRequest::MODE_DELETION)->getStatusCode());
            $this->assertEquals([], $mailLocales->all());
            $this->assertEquals('fr', $locales->getLocale());
        });

        $this->assertEquals(['de'], $mailLocales->all());
        $this->assertEquals('fr', $locales->getLocale());
    }

    /**
     * @return Collection<int, string> the locale each mail is sent in, filled as they are
     */
    private function captureMailLocales(): Collection
    {
        $container = $this->app()->getContainer();
        $mailLocales = new Collection();

        $container->make(Dispatcher::class)->listen(
            MessageSending::class,
            function () use ($container, $mailLocales): void {
                $mailLocales->push($container->make(LocaleManager::class)->getLocale());
            }
        );

        return $mailLocales;
    }

    #[Test]
    #[DataProvider('unusableLocales')]
    public function an_anonymization_falls_back_to_the_default_locale(mixed $locale): void
    {
        $this->prepareUsers(['preferences' => json_encode(['locale' => $locale])]);

        $response = $this->process(ErasureRequest::MODE_ANONYMIZATION);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue(User::find(5)->anonymized);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, ErasureRequest::find(7)->status);
    }

    public static function identitiesInUse(): array
    {
        return [
            'username' => [['username' => 'Anonymous7', 'email' => 'other@machine.local']],
            'email' => [['username' => 'other', 'email' => 'Anonymous7@flarum-gdpr.local']],
        ];
    }

    #[Test]
    #[DataProvider('identitiesInUse')]
    public function an_anonymization_uses_another_name_when_the_usual_one_is_in_use(array $identity): void
    {
        $this->prepareUsers([], [['id' => 6, 'password' => self::PASSWORD, 'is_email_confirmed' => 0] + $identity]);

        $response = $this->process(ErasureRequest::MODE_ANONYMIZATION);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertAnonymizedUnderAnotherName();

        $this->assertEquals($identity['username'], User::find(6)->username);
        $this->assertEquals($identity['email'], User::find(6)->email);
    }

    #[Test]
    public function the_scheduled_command_uses_another_name_when_the_usual_one_is_in_use(): void
    {
        $this->prepareUsers([], [['id' => 6, 'username' => 'Anonymous7', 'email' => 'other@machine.local', 'password' => self::PASSWORD]]);

        $this->app()->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        $this->assertAnonymizedUnderAnotherName();
    }

    #[Test]
    public function a_free_anonymous_identity_is_used_as_it_is(): void
    {
        $this->prepareUsers();

        $this->process(ErasureRequest::MODE_ANONYMIZATION);

        $this->assertEquals('Anonymous7', User::find(5)->username);
        $this->assertEquals('Anonymous7@flarum-gdpr.local', User::find(5)->email);
    }

    #[Test]
    public function an_anonymized_account_can_be_anonymized_again_under_its_own_name(): void
    {
        $this->prepareUsers(['username' => 'Anonymous7', 'email' => 'Anonymous7@flarum-gdpr.local', 'anonymized' => 1]);

        $response = $this->adminDelete(ErasureRequest::MODE_ANONYMIZATION);

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('Anonymous7', User::find(5)->username);
    }

    private function assertAnonymizedUnderAnotherName(): void
    {
        $user = User::find(5);

        $this->assertTrue($user->anonymized);
        $this->assertMatchesRegularExpression('/^Anonymous7-[a-z0-9]{10}$/', $user->username);
        $this->assertEquals($user->username.'@flarum-gdpr.local', $user->email);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, ErasureRequest::find(7)->status);
    }
}
