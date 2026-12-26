<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get(route('register'));

        $response->assertOk();
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post(route('register.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertDatabaseHas('users', [
            'email' => 'test@example.com',
            'first_name' => 'Test',
            'last_name' => 'User',
        ]);
    }

    public function test_a_refused_registration_names_its_fields_in_indonesian(): void
    {
        app()->setLocale('id');
        User::factory()->create(['email' => 'taken@example.com']);

        $this->post(route('register.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'taken@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertSessionHasErrors([
            'email' => 'Email sudah dipakai.',
            'password' => 'Kata sandi minimal berisi 8 karakter.',
        ]);
    }

    public function test_phone_number_is_optional_and_saved_when_valid(): void
    {
        $this->post(route('register.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'with-phone@example.com',
            'phone_number' => '0812 3456 7890',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'with-phone@example.com', 'phone_number' => '0812 3456 7890']);

        $this->post(route('logout'));
        $this->post(route('register.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'no-phone@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasNoErrors();

        $this->assertNull(User::findByEmail('no-phone@example.com')->phone_number);
    }

    public function test_an_invalid_phone_number_is_refused(): void
    {
        $this->from(route('register'))->post(route('register.store'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'bad-phone@example.com',
            'phone_number' => 'abc123',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('phone_number');

        $this->assertGuest();
    }

    public function test_registration_requires_first_and_last_name(): void
    {
        $response = $this->from(route('register'))->post(route('register.store'), [
            'first_name' => '',
            'last_name' => '',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertRedirect(route('register'));
        $response->assertSessionHasErrors(['first_name', 'last_name']);
        $this->assertGuest();
    }
}
