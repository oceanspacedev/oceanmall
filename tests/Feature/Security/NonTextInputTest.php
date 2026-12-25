<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A field sent as an array or object, or an id past the column's range, is the
 * visitor's mistake: it is answered (422, 404, an unfiltered list), never with
 * a server error.
 */
final class NonTextInputTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_forms_answer_an_array_as_invalid(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => ['a'], 'password' => 'x', 'device_name' => 'qa'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => ['x'], 'device_name' => 'qa'])->assertStatus(422);
        $this->postJson('/api/v1/auth/register', ['email' => ['a'], 'password' => ['x']])->assertStatus(422);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => ['a']])->assertStatus(422);

        Sanctum::actingAs(User::factory()->create());
        $this->patchJson('/api/v1/auth/profile', ['email' => ['a']])->assertStatus(422);
        $this->putJson('/api/v1/auth/password', ['current_password' => ['x'], 'password' => 'Baru-12345', 'password_confirmation' => 'Baru-12345'])->assertStatus(422);
        $this->deleteJson('/api/v1/auth/me', ['password' => ['x']])->assertStatus(422);
    }

    public function test_web_login_answers_an_array_as_invalid(): void
    {
        $this->post('/login', ['email' => ['a'], 'password' => 'x'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'a@example.com', 'password' => ['x']])->assertSessionHasErrors('password');
        $this->assertGuest();
    }

    #[DataProvider('listAddresses')]
    public function test_a_list_ignores_a_filter_sent_as_an_array(string $address): void
    {
        $this->get($address)->assertOk();
    }

    /** @return array<string, array{string}> */
    public static function listAddresses(): array
    {
        return [
            'shop sort' => ['/shop?sort[]=price_asc'],
            'shop search' => ['/shop?search[]=x'],
            'collections' => ['/api/v1/catalog/collections?q[]=x'],
            'products' => ['/api/v1/catalog/products?search[]=x&sort[]=y'],
        ];
    }

    public function test_an_id_longer_than_the_column_is_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/orders/99999999999999999999')->assertNotFound();
        $this->deleteJson('/api/v1/cart/items/99999999999999999999')->assertNotFound();
    }
}
