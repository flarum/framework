<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Console;

use Flarum\Console\AbstractCommand;
use Flarum\User\CredentialsRevoker;
use Flarum\User\LoginProvider;
use Flarum\User\User;
use Illuminate\Support\Enumerable;
use Illuminate\Support\LazyCollection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

class RevokeCredentialsCommand extends AbstractCommand
{
    public function __construct(
        protected CredentialsRevoker $credentials
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('users:revoke-credentials')
            ->setDescription('List accounts linked to a login provider more than a minute after they were registered, and revoke their credentials.')
            ->setHelp(<<<'HELP'
                Whoever registered an account before the owner of its email address signed in
                through a login provider may still be able to sign in to it.

                Without <info>--revoke</info>, this only lists accounts. With it, their password, sessions,
                API tokens and keys, and linked login providers are revoked. To sign in again, their
                users need a password reset, or a login provider that vouches for the account's email
                address: check that the address is the real owner's first.
                HELP)
            ->addArgument('user', InputArgument::IS_ARRAY, 'IDs of the accounts, instead of the unconfirmed ones linked after they were registered')
            ->addOption('confirmed', null, InputOption::VALUE_NONE, 'List accounts with a confirmed email address too')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Revoke the credentials of the accounts');
    }

    protected function fire(): int
    {
        /** @var string[] $ids */
        $ids = array_unique($this->input->getArgument('user'));
        $revoke = (bool) $this->input->getOption('revoke');
        $confirmed = (bool) $this->input->getOption('confirmed');

        if ($revoke && $confirmed && ! $ids) {
            $this->error('Most confirmed accounts were linked by their owner. Name the ones to revoke by ID.');

            return Command::INVALID;
        }

        $users = $ids ? User::query()->with('loginProviders')->findMany($ids) : $this->linkedAfterRegistration($confirmed);

        if ($ids && $unknown = array_diff($ids, $users->map(fn (User $user): string => (string) $user->id)->all())) {
            $this->error('There are no accounts with these IDs: '.OutputFormatter::escape(implode(', ', $unknown)));

            return Command::INVALID;
        }

        $found = [];

        // Not all at once: a large forum has tens of thousands of linked accounts.
        foreach ($users->chunk(500) as $chunk) {
            $this->list($chunk);
            array_push($found, ...$chunk->map(fn (User $user): int => $user->id)->values()->all());
        }

        if (! $found) {
            $this->info('No accounts found.');

            return Command::SUCCESS;
        }

        if (! $revoke) {
            $this->info($confirmed && ! $ids
                ? 'Nothing was changed. To revoke the credentials of accounts, give their IDs and add --revoke.'
                : 'Nothing was changed. Add --revoke to revoke the credentials of these accounts.');

            return Command::SUCCESS;
        }

        return $this->revoke($found, named: (bool) $ids);
    }

    /**
     * @return LazyCollection<int, User>
     */
    protected function linkedAfterRegistration(bool $confirmed): LazyCollection
    {
        return User::query()
            ->with('loginProviders')
            // Not whereHas(): SQLite would scan every link for each user.
            ->whereIn('id', LoginProvider::query()->select('user_id'))
            ->when(! $confirmed, fn ($query) => $query->where('is_email_confirmed', false))
            ->lazyById()
            // Signing up through a provider links it moments after the account is saved.
            ->filter(fn (User $user): bool => $user->loginProviders->contains(
                fn (LoginProvider $link): bool => ! $link->created_at
                    || ! $user->joined_at
                    || $link->created_at->gt($user->joined_at->copy()->addMinute())
            ));
    }

    /**
     * @param Enumerable<int, User> $users
     */
    protected function list(Enumerable $users): void
    {
        (new Table($this->output))
            ->setHeaders(['ID', 'Username', 'Email', 'Confirmed', 'Registered', 'Linked login providers'])
            ->setRows($users->map(fn (User $user): array => [
                $user->id,
                OutputFormatter::escape($user->username),
                OutputFormatter::escape($user->email),
                $user->is_email_confirmed ? 'yes' : 'no',
                $user->joined_at?->toDateTimeString(),
                $user->loginProviders
                    ->map(fn (LoginProvider $link): string => OutputFormatter::escape($link->provider).' ('.($link->created_at?->toDateTimeString() ?? 'no date').')')
                    ->implode(', '),
            ])->all())
            ->render();
    }

    /**
     * @param int[] $ids
     */
    protected function revoke(array $ids, bool $named): int
    {
        $revoked = 0;
        $failed = false;

        foreach ($ids as $id) {
            try {
                $user = User::query()->find($id)?->withCredentialsLock(function (?User $user) use ($named): ?User {
                    // Confirmed since it was listed, so it may be its owner's by now.
                    if (! $user || (! $named && $user->is_email_confirmed)) {
                        return null;
                    }

                    $this->credentials->revoke($user);

                    return $user;
                });

                if ($user) {
                    $revoked++;
                    $this->credentials->announce($user);
                }
            } catch (Throwable $e) {
                $failed = true;
                $this->error("Account $id: ".OutputFormatter::escape($e->getMessage()));
            }
        }

        $this->info("Revoked the credentials of $revoked account(s).");

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
