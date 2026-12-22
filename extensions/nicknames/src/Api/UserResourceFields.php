<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Nicknames\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Locale\TranslatorInterface;
use Flarum\Nicknames\RandomUsernameGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

class UserResourceFields
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected TranslatorInterface $translator
    ) {
    }

    public function __invoke(): array
    {
        $regex = $this->settings->get('flarum-nicknames.regex');

        if (! empty($regex)) {
            $regex = "/$regex/";
        }

        // Settings are always returned as strings from the DB. Coerce and only
        // apply the length constraint when the admin has configured a non-zero
        // value; an empty field saved from the admin panel would otherwise be
        // stored as '' and cast to 0, making maxLength(0) reject every value.
        $min = (int) $this->settings->get('flarum-nicknames.min');
        $max = (int) $this->settings->get('flarum-nicknames.max');

        return [
            Schema\Str::make('nickname')
                ->description('Write-only: the name to show instead of the username; null resets it.')
                ->visible(false)
                ->writable(function (User $user, Context $context) {
                    return $context->getActor()->can('editNickname', $user);
                })
                ->nullable()
                // Validation, and so the minimum length, skips blank strings.
                ->deserialize(fn (mixed $value) => is_string($value) && trim($value) === '' ? null : $value)
                // Reject characters used in markdown/HTML link syntax that email clients
                // may render as hyperlinks in notification emails.
                ->rule('not_regex:/[\[\]()<>]/')
                ->regex($regex ?? '', ! empty($regex))
                ->minLength($min, $min > 0)
                ->maxLength($max, $max > 0)
                ->unique('users', 'nickname', true, (bool) $this->settings->get('flarum-nicknames.unique'))
                ->unique('users', 'username', true, (bool) $this->settings->get('flarum-nicknames.unique'))
                ->validationMessages([
                    'nickname.regex' => $this->translator->trans('flarum-nicknames.api.invalid_nickname_message'),
                    'nickname.not_regex' => $this->translator->trans('flarum-nicknames.api.invalid_nickname_message'),
                ])
                ->set(function (User $user, ?string $nickname) {
                    $user->nickname = $user->username === $nickname ? null : $nickname;
                }),
            Schema\Boolean::make('canEditNickname')
                ->get(fn (User $user, Context $context) => $context->getActor()->can('editNickname', $user)),
        ];
    }

    public static function username(Schema\Str $field): Schema\Str
    {
        $settings = resolve(SettingsRepositoryInterface::class);

        $field = $field->unique('users', 'nickname', true, (bool) $settings->get('flarum-nicknames.unique'));

        // When randomization is enabled, username is not required if nickname is provided
        $randomEnabled = (bool) $settings->get('flarum-nicknames.random_username');
        if ($randomEnabled) {
            $field = $field->requiredOnCreateWithout(['token', 'nickname']);
        }

        // Use default() to provide a value when username is not sent
        $field = $field->default(function (Context $context) use ($randomEnabled) {
            // Only generate default for new users when randomization is enabled
            if ($context->creating() && $randomEnabled) {
                $generator = resolve(RandomUsernameGenerator::class);

                return $generator->generate();
            }

            return null;
        });

        // Override the set() callback for custom model assignment logic
        $field = $field->set(function (User $user, string $value) {
            if ($user->exists) {
                $user->rename($value);
            } else {
                $user->username = $value;
            }
        });

        return $field;
    }
}
