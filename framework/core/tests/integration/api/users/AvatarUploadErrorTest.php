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

class AvatarUploadErrorTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    public static function uploadErrors(): array
    {
        return [
            'exceeds upload_max_filesize' => [UPLOAD_ERR_INI_SIZE, 'The avatar is too large.'],
            'exceeds MAX_FILE_SIZE' => [UPLOAD_ERR_FORM_SIZE, 'The avatar is too large.'],
            'no file' => [UPLOAD_ERR_NO_FILE, 'The avatar field is required.'],
            'partial upload' => [UPLOAD_ERR_PARTIAL, 'The avatar failed to upload.'],
            'no temporary directory' => [UPLOAD_ERR_NO_TMP_DIR, 'The avatar failed to upload.'],
            'cannot write to disk' => [UPLOAD_ERR_CANT_WRITE, 'The avatar failed to upload.'],
            'stopped by an extension' => [UPLOAD_ERR_EXTENSION, 'The avatar failed to upload.'],
        ];
    }

    #[Test]
    #[DataProvider('uploadErrors')]
    public function upload_error_is_reported_with_a_translated_message(int $error, string $message): void
    {
        $response = $this->send(
            $this->request('POST', '/api/users/2/avatar', ['authenticatedAs' => 2])
                ->withUploadedFiles(['avatar' => new UploadedFile(new Stream('php://memory', 'r'), 0, $error, 'avatar.png', 'image/png')])
        );

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals('/data/attributes/avatar', $body['errors'][0]['source']['pointer'] ?? null);
        $this->assertEquals($message, $body['errors'][0]['detail'] ?? null);
    }
}
