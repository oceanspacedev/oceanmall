<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Shopper\Livewire\Pages\Auth\Login;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Run against a freshly migrated, disposable DB; committed fixtures must be visible to the child. */
final class StaffTwoFactorPostgresWaitTest extends TestCase
{
    public static function operations(): array
    {
        $cases = [];
        foreach (['rotate', 'cancel', 'supersede', 'api', 'shopper', 'web', 'api-replay', 'shopper-replay', 'web-replay', 'api-unconfirmed', 'shopper-unconfirmed'] as $name) {
            $cases[$name] = [$name];
        }

        return $cases;
    }

    #[DataProvider('operations')]
    public function test_competing_writer(string $operation): void
    {
        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('Requires two PHP processes on a migrated qa_l3_wait_* PostgreSQL scratch database.');
        }
        $this->assertStringStartsWith('qa_l3_wait_', DB::selectOne('select current_database() as name')->name);
        if ($id = getenv('L3_WAIT_USER')) {
            DB::selectOne("select set_config('application_name', ?, false)", ['l3-wait-'.$id]);
            $this->runWaiter(User::findOrFail($id), $operation);

            return;
        }

        Role::findOrCreate(config('shopper.admin.roles.admin'), 'web');
        $codes = encrypt(json_encode(['used-first', 'used-second']));
        $secret = encrypt((new Google2FA)->generateSecretKey());
        $user = User::factory()->create([
            'store_two_factor_pending_secret' => $secret,
            'store_two_factor_pending_recovery_codes' => $codes,
            'store_two_factor_secret' => $secret,
            'store_two_factor_recovery_codes' => $codes,
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $codes,
        ]);
        $user->assignRole(config('shopper.admin.roles.admin'));
        $replacement = encrypt(json_encode(['new-only', 'used-second']));
        $field = match (true) {
            str_starts_with($operation, 'shopper') => 'store_two_factor_recovery_codes',
            str_starts_with($operation, 'api'), str_starts_with($operation, 'web') => 'two_factor_recovery_codes',
            default => 'store_two_factor_pending_recovery_codes',
        };
        $nextSecret = $operation === 'cancel' ? null : encrypt((new Google2FA)->generateSecretKey());
        $child = new Process([PHP_BINARY, '-d', 'memory_limit=1G', 'vendor/bin/phpunit', '--do-not-cache-result', '--filter',
            '/test_competing_writer.*"'.$operation.'"$/', __FILE__], base_path(), ['L3_WAIT_USER' => (string) $user->id]);
        try {
            DB::transaction(function () use ($user, $field, $operation, $replacement, $nextSecret, $child): void {
                $changes = [$field => $replacement];
                if (in_array($operation, ['cancel', 'supersede'], true)) {
                    $changes['store_two_factor_pending_secret'] = $nextSecret;
                    $changes[$field] = $operation === 'cancel' ? null : $replacement;
                } elseif (str_ends_with($operation, '-unconfirmed')) {
                    $changes[$operation === 'api-unconfirmed' ? 'two_factor_confirmed_at' : 'store_two_factor_secret'] = null;
                }
                User::whereKey($user->id)->update($changes);
                $child->start();
                $deadline = microtime(true) + 12;
                do {
                    DB::select('select pg_stat_clear_snapshot()');
                    if (DB::selectOne('select exists(select from pg_stat_activity where application_name = ?
                        and pg_backend_pid() = any(pg_blocking_pids(pid))) as blocked', ['l3-wait-'.$user->id])->blocked) {
                        return;
                    }
                    usleep(20_000);
                } while ($child->isRunning() && microtime(true) < $deadline);
                $this->fail('No child blocked on our transaction. '.$child->getOutput().$child->getErrorOutput());
            });
            $this->assertSame(0, $child->wait(), $child->getOutput().$child->getErrorOutput());
        } finally {
            $child->stop();
        }
        $user->refresh();
        if ($operation === 'rotate') {
            $this->assertSame($replacement, $user->store_two_factor_recovery_codes);
            $this->assertNull($user->store_two_factor_pending_secret);
        } elseif (in_array($operation, ['cancel', 'supersede'], true)) {
            $this->assertSame($codes, $user->store_two_factor_recovery_codes);
            $this->assertSame($secret, $user->store_two_factor_secret);
            $this->assertSame($nextSecret, $user->store_two_factor_pending_secret);
            $this->assertSame($operation === 'cancel' ? null : $replacement, $user->store_two_factor_pending_recovery_codes);
        } else {
            $remaining = json_decode(decrypt($user->$field), true);
            $this->assertContains('new-only', $remaining);
            $this->assertNotContains('used-first', $remaining);
            $this->assertSame(str_contains($operation, '-'), in_array('used-second', $remaining, true));
        }
    }

    private function runWaiter(User $user, string $operation): void
    {
        $replay = str_ends_with($operation, '-replay');
        $denied = $replay || str_ends_with($operation, '-unconfirmed');
        $code = $replay ? 'used-first' : 'used-second';
        if (str_starts_with($operation, 'shopper')) {
            config(['shopper.auth.2fa_enabled' => true]);
            $login = Livewire::test(Login::class)->set('data.email', $user->email)->set('data.password', 'password')
                ->call('authenticate')->set('useRecoveryCode', true)->set('twoFactorData.recovery_code', $code)->call('authenticate');
            $denied ? $login->assertHasErrors('twoFactorData.recovery_code') : $login->assertHasNoErrors();
            $this->assertSame(! $denied, auth()->check());
        } elseif (str_starts_with($operation, 'api')) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'code' => $code])
                ->assertStatus($denied ? 422 : 200);
            $this->assertSame(! $denied, $user->tokens()->exists());
        } elseif (str_starts_with($operation, 'web')) {
            $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
            $response = $this->post(route('two-factor.login'), ['recovery_code' => $code]);
            $denied ? $response->assertSessionHasErrors('recovery_code') : $response->assertSessionHasNoErrors();
            $this->assertSame(! $denied, auth()->check());
        } else {
            StaffTwoFactor::beginEnrolment($user);
            $otp = (new Google2FA)->getCurrentOtp(decrypt($user->store_two_factor_pending_secret));
            $this->assertSame($operation === 'rotate', app(StaffTwoFactor::class)->confirmPendingStoreSecret($user, $otp));
        }
    }
}
