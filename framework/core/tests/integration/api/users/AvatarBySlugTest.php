<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\users;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class AvatarBySlugTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        // Usernames PHP reads as numbers: `1e0` is 1 as an int, `2abc` casts to 2.
        $this->prepareDatabase([
            User::class => [
                $this->normalUser() + ['avatar_url' => 'normal.png'],
                ['id' => 3, 'username' => '1e0', 'email' => '1e0@machine.local', 'is_email_confirmed' => 1, 'avatar_url' => null],
                ['id' => 4, 'username' => '2abc', 'email' => '2abc@machine.local', 'is_email_confirmed' => 1, 'avatar_url' => null],
            ],
        ]);

        $this->database()->table('users')->where('id', 1)->update(['avatar_url' => 'admin.png']);
    }

    public static function numericUsernames(): array
    {
        return [
            'exponent username, other user is the admin' => [3, '1e0', 1, 'admin.png'],
            'leading-digit username, other user is a member' => [4, '2abc', 2, 'normal.png'],
        ];
    }

    protected function avatarFile(): UploadedFile
    {
        $path = __DIR__.'/../../../fixtures/assets/avatar.png';

        return new UploadedFile(new Stream($path), filesize($path), UPLOAD_ERR_OK, 'avatar.png', 'image/png');
    }

    protected function rawAvatar(int $id): ?string
    {
        return $this->database()->table('users')->where('id', $id)->value('avatar_url');
    }

    #[Test]
    #[DataProvider('numericUsernames')]
    public function uploading_by_slug_only_changes_the_slugs_user(int $actorId, string $username, int $otherId, string $otherAvatar): void
    {
        $response = $this->send(
            $this->request('POST', "/api/users/$username/avatar", ['authenticatedAs' => $actorId])
                ->withQueryParams(['bySlug' => '1'])
                ->withUploadedFiles(['avatar' => $this->avatarFile()])
        );

        $this->assertEquals($otherAvatar, $this->rawAvatar($otherId), (string) $response->getBody());
        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull($this->rawAvatar($actorId));
    }

    #[Test]
    public function removing_by_slug_only_changes_the_slugs_user(): void
    {
        $this->database()->table('users')->where('id', 3)->update(['avatar_url' => 'own.png']);

        $response = $this->send(
            $this->request('DELETE', '/api/users/1e0/avatar', ['authenticatedAs' => 3])
                ->withQueryParams(['bySlug' => '1'])
        );

        $this->assertEquals('admin.png', $this->rawAvatar(1), (string) $response->getBody());
        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull($this->rawAvatar(3));
    }
}
