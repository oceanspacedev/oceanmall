<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Support\DemoAccounts;
use Illuminate\Console\Command;

/**
 * Whether the demo administrator and the test customer (and any staff
 * account) still have the password written in this repository, and a way to
 * end that (App\Support\DemoAccounts): on a shared host that password is public.
 */
final class DemoAccountPasswords extends Command
{
    protected $signature = 'accounts:demo-passwords
        {--rotate : Give every account that has the documented password a random one, shown once}
        {--also-changed : With --rotate, also the demo accounts whose password is no longer the documented one (changed by someone else)}';

    protected $description = 'Report (and with --rotate replace) the documented password of the demo and staff accounts';

    public function handle(): int
    {
        $local = DemoAccounts::allowedHere();

        $this->line('Host: '.((string) config('app.url') ?: '(APP_URL is empty)').' · '.($local
            ? 'local development host, the documented password is expected here'
            : 'shared host, the documented password is public here'));

        $exposed = DemoAccounts::exposed();
        $listed = DemoAccounts::seeded()->merge($exposed)->unique(static fn (User $user): mixed => $user->getKey())->values();

        if ($listed->isEmpty()) {
            $this->info('No demo account, and no staff account with the documented password: nothing to do.');

            return self::SUCCESS;
        }

        $this->table(['Account', 'Roles', 'Password', 'Two-step login'], $listed->map(static fn (User $user): array => [
            $user->email,
            $user->getRoleNames()->implode(', ') ?: '-',
            DemoAccounts::hasDocumentedPassword($user) ? 'DOCUMENTED' : 'changed',
            DemoAccounts::hasSecondFactor($user) ? 'enrolled' : '-',
        ])->all());

        if (! $this->option('rotate')) {
            return $this->verdict($local, $exposed->count());
        }

        $rotating = $this->option('also-changed') ? $listed : $exposed;

        if ($rotating->isEmpty()) {
            $this->info('No account has the documented password: nothing rotated. If a demo account was changed by someone else, add --also-changed.');

            return self::SUCCESS;
        }

        foreach ($rotating as $user) {
            $hadSecondFactor = DemoAccounts::hasSecondFactor($user);

            $this->line($user->email.'  new password: '.DemoAccounts::rotate($user).($hadSecondFactor ? '  (two-step login removed: enrol again after signing in)' : ''));
        }

        $this->warn('Shown once: store them now. App tokens of these accounts are deleted, their web sessions end on the next request and their two-step login is removed.');

        return self::SUCCESS;
    }

    private function verdict(bool $local, int $exposed): int
    {
        if ($exposed === 0) {
            $this->info('No account has the documented password. A demo account shown as "changed" that you did not change yourself: run with --rotate --also-changed.');

            return self::SUCCESS;
        }

        if ($local) {
            $this->line('Nothing to change on a local development host. Use --rotate to replace the password anyway.');

            return self::SUCCESS;
        }

        $this->error($exposed.' account(s) can be signed in to by anyone who has read the repository. Run again with --rotate.');

        return self::FAILURE;
    }
}
