<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Account\DeleteCustomerAccount;
use App\Models\Product;
use App\Models\User;
use App\Support\CustomerCart;
use App\Support\CustomerGone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Tests\TestCase;

/**
 * A login merge, or the first cart of a customer, that held the customer
 * after the account was deleted stops there (CartLock::holdCustomer():
 * CustomerGone, an AuthenticationException): the request is answered as
 * signed out, and the guest cart stays the guest's, as it was. A deletion
 * that finds the account already gone has nothing left to do.
 *
 * Before, the merge went on for the deleted customer: it adopted the guest
 * cart for a users row that no longer existed (PostgreSQL 23503, a foreign
 * key error; AccountDeletionDuringLoginPostgresTest replays the race).
 */
final class LoginMergeDeletedCustomerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_merge_for_a_deleted_customer_stops_and_keeps_the_guest_cart(): void
    {
        [$gone, $guest, $token] = $this->deletedCustomerWithGuestCart();

        try {
            resolve(CustomerCart::class)->current($gone, $token);
            $this->fail('The merge went on for a deleted customer.');
        } catch (CustomerGone) {
        }

        $this->assertGuestCartKept($guest, $token);
    }

    public function test_the_app_answers_a_deleted_customer_as_signed_out(): void
    {
        [$gone, $guest, $token] = $this->deletedCustomerWithGuestCart();
        Sanctum::actingAs($gone);

        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')->assertUnauthorized();

        $this->assertGuestCartKept($guest, $token);
    }

    public function test_a_deletion_of_an_account_already_gone_does_nothing(): void
    {
        [$gone, $guest, $token] = $this->deletedCustomerWithGuestCart();

        resolve(DeleteCustomerAccount::class)->handle($gone);

        $this->assertGuestCartKept($guest, $token);
    }

    /**
     * @return array{0: User, 1: Cart, 2: string}
     */
    private function deletedCustomerWithGuestCart(): array
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $guest = Cart::query()->create(['currency_code' => 'IDR', 'metadata' => ['guest_token' => $token = (string) Str::uuid()]]);
        $guest->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => 2, 'unit_price_amount' => 50000]);

        // The account, deleted on another device while this request ran.
        $user = User::factory()->create();
        User::query()->whereKey($user->id)->delete();

        return [$user, $guest, $token];
    }

    private function assertGuestCartKept(Cart $guest, string $token): void
    {
        $kept = Cart::query()->sole();
        $this->assertSame($guest->id, $kept->id);
        $this->assertNull($kept->customer_id, 'The guest cart is still the guest\'s.');
        $this->assertSame($token, $kept->metadata['guest_token'] ?? null);
        $this->assertSame(2, (int) $kept->lines()->sole()->quantity);
    }
}
