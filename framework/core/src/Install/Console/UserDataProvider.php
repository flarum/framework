<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Install\Console;

use Flarum\Install\AdminUser;
use Flarum\Install\BaseUrl;
use Flarum\Install\DatabaseConfig;
use Flarum\Install\Installation;
use Flarum\Install\ValidationFailed;
use Illuminate\Support\Str;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

class UserDataProvider implements DataProviderInterface
{
    protected BaseUrl $baseUrl;

    public function __construct(
        protected InputInterface $input,
        protected OutputInterface $output,
        protected QuestionHelper $questionHelper
    ) {
    }

    public function configure(Installation $installation): Installation
    {
        return $installation
            ->debugMode(false)
            ->baseUrl($this->getBaseUrl())
            ->databaseConfig($this->getDatabaseConfiguration())
            ->adminUser($this->getAdminUser())
            ->settings($this->getSettings());
    }

    private function getDatabaseConfiguration(): DatabaseConfig
    {
        $driver = $this->ask('Database driver (mysql, mariadb, sqlite, pgsql) (Default: mysql):', 'mysql');
        $port = match ($driver) {
            'mysql', 'mariadb' => 3306,
            'pgsql' => 5432,
            default => 0,
        };

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'])) {
            $host = $this->ask('Database host (required):', required: true);

            if (Str::contains($host, ':')) {
                [$host, $port] = explode(':', $host, 2);
            }
        }

        $database = $this->ask('Database name (required):', required: true);

        if ($driver === 'pgsql') {
            $schema = $this->ask('Schema (Default: public):', 'public');
        }

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'])) {
            $user = $this->ask('Database user (required):', required: true);
            $password = $this->secret('Database password:');
        }

        $prefix = $this->ask('Prefix:');

        return new DatabaseConfig(
            $driver,
            $host ?? null,
            intval($port),
            $database,
            $schema ?? null,
            $user ?? null,
            $password ?? null,
            $prefix ?? null
        );
    }

    private function getBaseUrl(): BaseUrl
    {
        $baseUrl = $this->ask('Base URL (Default: http://flarum.localhost):', 'http://flarum.localhost');

        return $this->baseUrl = BaseUrl::fromString($baseUrl);
    }

    private function getAdminUser(): AdminUser
    {
        return new AdminUser(
            $this->ask('Admin username (Default: admin):', 'admin'),
            $this->askForAdminPassword(),
            $this->ask('Admin email address (required):', required: true)
        );
    }

    private function askForAdminPassword(): string
    {
        $blankAnswers = 0;

        while (true) {
            // QuestionHelper returns null, not '', for an empty or whitespace-only answer.
            $password = (string) $this->secret('Admin password (required >= 8 characters):');

            // Hidden questions also return null when input runs out (piped input, Ctrl-D, non-interactive),
            // which can't be told apart from a blank answer, so give up rather than ask forever.
            if ($password === '' && ++$blankAnswers >= 3) {
                throw new MissingInputException('Aborted.');
            }

            if ($error = AdminUser::validatePassword($password)) {
                $this->validationError($error);
                continue;
            }

            $confirmation = $this->secret('Admin password (confirmation):');

            if ($password !== $confirmation) {
                $this->validationError('The password did not match its confirmation.');
                continue;
            }

            return $password;
        }
    }

    private function getSettings(): array
    {
        $title = $this->ask('Forum title:');

        return [
            'forum_title' => $title,
            'mail_from' => $this->baseUrl->toEmail('noreply'),
            'welcome_title' => 'Welcome to '.$title,
        ];
    }

    private function ask(string $question, ?string $default = null, bool $required = false): mixed
    {
        $question = new Question("<question>$question</question> ", $default);

        if ($required) {
            $question->setValidator(function ($value) {
                if (empty($value)) {
                    throw new ValidationFailed('This value is required');
                }

                return $value;
            });
        }

        return $this->questionHelper->ask($this->input, $this->output, $question);
    }

    private function secret(string $question): mixed
    {
        $question = new Question("<question>$question</question> ");

        $question->setHidden(true)->setHiddenFallback(true);

        return $this->questionHelper->ask($this->input, $this->output, $question);
    }

    private function validationError(string $message): void
    {
        $this->output->writeln("<error>$message</error>");
        $this->output->writeln('Please try again.');
    }
}
