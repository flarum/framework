<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Install;

use Carbon\Carbon;
use Illuminate\Hashing\BcryptHasher;

readonly class AdminUser
{
    public function __construct(
        private string $username,
        #[\SensitiveParameter] private string $password,
        private string $email
    ) {
        $this->validate();
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getAttributes(): array
    {
        return [
            'username' => $this->username,
            'email' => $this->email,
            'password' => (new BcryptHasher)->make($this->password),
            'joined_at' => Carbon::now(),
            'is_email_confirmed' => 1,
        ];
    }

    private function validate(): void
    {
        if (! filter_var($this->email, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationFailed('You must enter a valid email.');
        }

        if (! $this->username || preg_match('/[^a-z0-9_-]/i', $this->username)) {
            throw new ValidationFailed('Username can only contain letters, numbers, underscores, and dashes.');
        }

        if ($error = self::validatePassword($this->password)) {
            throw new ValidationFailed($error);
        }
    }

    /**
     * Check a password against the same rules UserValidator applies (`required`, `min:8`):
     * blank or whitespace-only passwords are rejected, and length is counted in characters.
     *
     * @return string|null The error message, or null if the password is acceptable.
     */
    public static function validatePassword(#[\SensitiveParameter] string $password): ?string
    {
        if (trim($password) === '' || mb_strlen($password) < 8) {
            return 'Password must be at least 8 characters.';
        }

        return null;
    }
}
