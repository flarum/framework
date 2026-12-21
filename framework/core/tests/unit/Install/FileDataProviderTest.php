<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Install;

use Flarum\Foundation\Paths;
use Flarum\Install\Console\FileDataProvider;
use Flarum\Install\Installation;
use Flarum\Install\ValidationFailed;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

class FileDataProviderTest extends TestCase
{
    private ?string $configFile = null;

    protected function tearDown(): void
    {
        if ($this->configFile) {
            @unlink($this->configFile);
        }

        parent::tearDown();
    }

    #[DataProvider('missingPasswordProvider')]
    public function test_it_requires_an_admin_password(string $contents)
    {
        $this->expectException(ValidationFailed::class);
        $this->expectExceptionMessage('adminUser.password');

        $this->configure($contents);
    }

    public static function missingPasswordProvider(): array
    {
        return [
            'no adminUser (YAML)' => ["baseUrl: http://flarum.test\n"],
            'no password (YAML)' => ["adminUser:\n  username: admin\n  email: admin@example.com\n"],
            'null password (YAML)' => ["adminUser:\n  username: admin\n  password: ~\n  email: admin@example.com\n"],
            'no password (JSON)' => ['{"adminUser": {"username": "admin", "email": "admin@example.com"}}'],
            'null password (JSON)' => ['{"adminUser": {"username": "admin", "password": null, "email": "admin@example.com"}}'],
        ];
    }

    public function test_it_accepts_a_configured_admin_password()
    {
        $installation = $this->configure("adminUser:\n  username: admin\n  password: correct-horse\n  email: admin@example.com\n");

        $this->assertInstanceOf(Installation::class, $installation);
    }

    private function configure(string $contents): Installation
    {
        $this->configFile = tempnam(sys_get_temp_dir(), 'flarum-install-');
        file_put_contents($this->configFile, $contents);

        $input = new ArrayInput(
            ['--file' => $this->configFile],
            new InputDefinition([new InputOption('file', 'f', InputOption::VALUE_REQUIRED)])
        );

        $paths = new Paths(['base' => sys_get_temp_dir(), 'public' => sys_get_temp_dir(), 'storage' => sys_get_temp_dir()]);

        return (new FileDataProvider($input))->configure(new Installation($paths));
    }
}
