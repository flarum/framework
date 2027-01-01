<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extension\Console;

use Flarum\Extension\SecurityAdvisoriesFetcher;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

class SyncSecurityAdvisoriesCommand extends Command
{
    protected $signature = 'extensions:sync-advisories {--notify : Email admins about advisories they have not been emailed about}';
    protected $description = 'Check Flarum and the installed extensions for known security vulnerabilities.';

    public function handle(SecurityAdvisoriesFetcher $fetcher): int
    {
        $this->info('Fetching security advisories...');

        try {
            $status = $fetcher->sync($this->option('notify'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($status['advisories'] === []) {
            $this->info('No known security advisories affect the versions that were checked.');
        } else {
            $this->table(
                ['Package', 'Severity', 'Advisory', 'Link'],
                array_map(fn (array $advisory): array => array_map(
                    fn (?string $value): string => OutputFormatter::escape((string) $value),
                    [$advisory['package'], $advisory['severity'], $advisory['title'], $advisory['link']]
                ), $status['advisories'])
            );
        }

        if ($status['unchecked'] !== []) {
            $this->warn('Not checked, as Packagist has no data on them or they are development versions: '.implode(', ', $status['unchecked']));
        }

        return self::SUCCESS;
    }
}
