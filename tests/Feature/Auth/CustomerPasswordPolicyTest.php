<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CustomerPasswordPolicyTest extends TestCase
{
    use RefreshDatabase;

    public static function registrationRoutes(): array
    {
        return [['/register'], ['/api/v1/auth/register']];
    }

    #[DataProvider('registrationRoutes')]
    public function test_registration_accepts_eight_lowercase_letters_and_requires_confirmation(string $url): void
    {
        // Even when the app default is the strict staff rule, customers keep the 8-character rule.
        PasswordRule::defaults(PasswordRule::min(12)->mixedCase()->letters()->numbers()->symbols());
        $profile = ['first_name' => 'Ayu', 'last_name' => 'Melati', 'email' => 'ayu@example.com'];

        foreach (['abcdefg', 'abcdef😀', '        '] as $short) {
            $this->postJson($url, $profile + $this->password($short))->assertJsonValidationErrors('password');
        }
        $this->postJson($url, $profile + ['password' => 'abcdefgh', 'password_confirmation' => 'different'])
            ->assertJsonValidationErrors('password');
        $this->postJson($url, $profile + $this->password('abcdefgh'))->assertCreated();
        $this->assertTrue(Hash::check('abcdefgh', User::findByEmail($profile['email'])->password));
    }

    public function test_customers_can_change_to_eight_characters_unless_the_password_was_leaked(): void
    {
        $this->productionPolicy();
        $user = $this->account('user');

        $this->actingAs($user)->putJson('/settings/password', ['current_password' => 'password'] + $this->password('leakedpw'))
            ->assertJsonValidationErrors('password');
        $this->putJson('/settings/password', ['current_password' => 'password'] + $this->password('abcdefgh'))
            ->assertRedirect();
        $this->assertTrue(Hash::check('abcdefgh', $user->fresh()->password));

        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('mobile')->plainTextToken)
            ->putJson('/api/v1/auth/password', ['current_password' => 'abcdefgh'] + $this->password('abcdefg😀'))
            ->assertOk();
        $this->assertTrue(Hash::check('abcdefg😀', $user->fresh()->password));
    }

    public static function resetRoutes(): array
    {
        return [['/reset-password'], ['/api/v1/auth/reset-password']];
    }

    #[DataProvider('resetRoutes')]
    public function test_reset_validates_the_customer_password_and_keeps_the_token_after_a_refusal(string $url): void
    {
        $this->productionPolicy();
        $user = $this->account('user');
        $link = ['email' => $user->email, 'token' => Password::createToken($user)];

        $this->postJson($url, $link + $this->password('leakedpw'))->assertJsonValidationErrors('password');
        $this->postJson($url, $link + $this->password('abcdefgh'))->assertOk();
        $this->assertTrue(Hash::check('abcdefgh', $user->fresh()->password));
    }

    #[DataProvider('resetRoutes')]
    public function test_reset_enforces_staff_rules_only_after_verifying_the_token_even_if_suspended(string $url): void
    {
        $this->productionPolicy();
        $staff = $this->account('administrator');
        $staff->suspend();
        $this->postJson($url, ['email' => $staff->email, 'token' => 'invalid'] + $this->password('abcdefgh'))
            ->assertUnprocessable()->assertJsonMissingValidationErrors('password');

        $link = ['email' => $staff->email, 'token' => Password::createToken($staff)];
        $this->postJson($url, $link + $this->password('abcdefghijkl'))->assertJsonValidationErrors('password');
        $this->postJson($url, $link + $this->password('Staff-Policy-2026!'))->assertOk();
        $this->assertTrue(Hash::check('Staff-Policy-2026!', $staff->fresh()->password));
    }

    public function test_direct_dashboard_access_keeps_the_staff_rules_on_both_change_routes(): void
    {
        $this->productionPolicy();
        $staff = User::factory()->create();
        $staff->givePermissionTo(Permission::findOrCreate('access_dashboard', 'web'));
        $data = ['current_password' => 'password'] + $this->password('abcdefgh');

        $this->actingAs($staff)->putJson('/settings/password', $data)->assertJsonValidationErrors('password');
        $this->app['auth']->forgetGuards();
        $this->withToken($staff->createToken('mobile')->plainTextToken)
            ->putJson('/api/v1/auth/password', $data)->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check('password', $staff->fresh()->password));
    }

    public function test_registration_and_reset_hints_match_the_account_policy(): void
    {
        $this->productionPolicy();
        $staff = $this->account('administrator');
        $customer = $this->account('user');

        $this->get('/register')->assertInertia(fn (Assert $page) => $page->where('passwordRules', 'minlength: 8;'));
        $this->get('/reset-password/invalid?email[]=foo')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('passwordRules', 'minlength: 8;'));
        $this->actingAs($customer)->withSession(['auth.password_confirmed_at' => time()])->get('/settings/security')
            ->assertInertia(fn (Assert $page) => $page->where('passwordRules', 'minlength: 8;'));
        $this->app['auth']->forgetGuards();
        $this->get(route('password.reset', ['token' => 'invalid', 'email' => $staff->email]))
            ->assertInertia(fn (Assert $page) => $page->where('passwordRules', 'minlength: 8;'));
        $this->get(route('password.reset', ['token' => Password::createToken($customer), 'email' => $customer->email]))
            ->assertInertia(fn (Assert $page) => $page->where('passwordRules', 'minlength: 8;'));
        $this->get(route('password.reset', ['token' => Password::createToken($staff), 'email' => $staff->email]))
            ->assertInertia(fn (Assert $page) => $page->where('passwordRules', 'minlength: 12; required: lower; required: upper; required: digit; required: special;'));
        $this->actingAs($staff)->withSession(['auth.password_confirmed_at' => time()])->get('/settings/security')
            ->assertInertia(fn (Assert $page) => $page->where('passwordRules', 'minlength: 12; required: lower; required: upper; required: digit; required: special;'));
    }

    private function productionPolicy(): void
    {
        $this->app['env'] = 'production';
        $this->withHeader('Sec-Fetch-Site', 'same-origin');
        $this->mock(UncompromisedVerifier::class)->shouldReceive('verify')
            ->andReturnUsing(static fn (array $data): bool => $data['value'] !== 'leakedpw');
    }

    private function account(string $role): User
    {
        return User::factory()->create()->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function password(string $value): array
    {
        return ['password' => $value, 'password_confirmation' => $value];
    }
}
