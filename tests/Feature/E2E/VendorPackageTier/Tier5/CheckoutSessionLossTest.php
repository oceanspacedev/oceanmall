<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Models\Product;
use App\Models\User;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Models\Order;
use Tests\Feature\E2E\VendorPackageTier\Support\Concerns\InteractsWithBrowserSession;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * A checkout request whose session the store lost (signed out in another
 * tab, expired, evicted) neither stores that session again nor answers the
 * browser with a session cookie: the browser keeps the cookie it holds now.
 *
 * Lost right after the request loaded it, the session counts as lost, not
 * as a first visit: a cache store (Redis) would otherwise write the sign-in
 * back. Lost while checkout waits on the courier, while another tab signs
 * in again, the late answer leaves that new sign-in in place.
 */
final class CheckoutSessionLossTest extends VendorPackageTierTestCase
{
    use InteractsWithBrowserSession;

    private Product $product;

    /** Runs once, when Komerce is next asked for a tariff. */
    private ?Closure $whileQuoting = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = $this->fixtures->createStockedProduct(100000, 10, 500);
        $this->applyTier('delivery_only')->withRoute(
            KomerceHttpFakeBuilder::DELIVERY_BASE.'/tariff/api/v1/calculate*',
            function (Request $request) {
                if (($whileQuoting = $this->whileQuoting) !== null) {
                    $this->whileQuoting = null;
                    $whileQuoting();
                }

                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => ['calculate_reguler' => [[
                        'shipping_name' => 'JNE',
                        'service_name' => 'JNEFlat',
                        'weight' => 1,
                        'is_cod' => false,
                        'shipping_cost' => 12000,
                        'shipping_cashback' => 0,
                        'shipping_cost_net' => 12000,
                        'grandtotal' => 112000,
                        'service_fee' => 0,
                        'etd' => '1-2 day',
                    ]], 'calculate_cargo' => [], 'calculate_instant' => []],
                ]);
            },
        )->apply();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function requests(): array
    {
        $cases = [];

        foreach (['database', 'cache'] as $store) {
            $cases["{$store} store, checkout page"] = [$store, 'page'];
            $cases["{$store} store, place order"] = [$store, 'order'];
        }

        return $cases;
    }

    #[DataProvider('requests')]
    public function test_a_session_lost_right_after_the_request_loaded_it_is_not_stored_again(string $store, string $request): void
    {
        [$buyer, $revision] = $this->signedInBuyerAtConfirmation($store);

        $this->afterSessionLoad = fn () => $this->endStoredSession($this->browserSession);
        $response = $this->send($request, $buyer, $revision);

        $this->assertNull($this->afterSessionLoad, 'The request loaded the session.');
        $this->assertNull($this->storedSession($this->browserSession), 'The lost session is not stored again.');
        $this->assertBrowserKeepsItsCookie($response);
        $this->assertNothingOrdered($request);
    }

    #[DataProvider('requests')]
    public function test_a_late_checkout_answer_leaves_a_sign_in_made_meanwhile(string $store, string $request): void
    {
        [$buyer, $revision] = $this->signedInBuyerAtConfirmation($store);

        // While checkout waits on the courier, another tab signs out and in
        // again: the browser now sends the new session.
        $newSession = null;
        $this->whileQuoting = function () use ($buyer, &$newSession): void {
            $this->endStoredSession($this->browserSession);
            $newSession = $this->storeSignedInSession($buyer);
        };

        $response = $this->send($request, $buyer, $revision);

        $this->assertIsString($newSession, 'Checkout asked the courier.');
        $this->assertBrowserKeepsItsCookie($response);
        $this->assertNull($this->storedSession($this->browserSession), 'The lost session is not stored again.');
        $this->assertTrue($this->signsIn($this->storedSession($newSession)), 'The new sign-in is kept.');
        $this->assertNothingOrdered($request);

        if ($store === 'database') {
            $this->assertSame([$newSession], DB::table('sessions')->pluck('id')->all(), 'No other session is made.');
        }
    }

    /**
     * Single tab, nothing lost: the browser gets its session cookie and the
     * sign-in is stored as before.
     */
    #[DataProvider('requests')]
    public function test_a_session_kept_by_the_store_is_saved_and_handed_back(string $store, string $request): void
    {
        [$buyer, $revision] = $this->signedInBuyerAtConfirmation($store);

        $response = $this->send($request, $buyer, $revision);

        $this->assertSame($this->browserSession, $response->getCookie((string) config('session.cookie'))?->getValue());
        $this->assertTrue($this->signsIn($this->storedSession($this->browserSession)));

        if ($request === 'order') {
            $response->assertSessionHasNoErrors();
            $this->assertSame(1, Order::query()->count());
        }
    }

    /**
     * @return array{0: User, 1: mixed} the buyer and the checkout revision the confirmation step shows
     */
    private function signedInBuyerAtConfirmation(string $store): array
    {
        $this->inBrowserSession($store);
        ['user' => $buyer] = $this->webCustomerWithCart($this->product, 1, 100000);
        $this->webSaveShippingAddress($buyer)->assertSessionHasNoErrors();
        $this->webLoadCheckout($buyer, 2)->assertOk();
        $this->webPickShippingOption($buyer, 'jne:JNEFlat')->assertSessionHasNoErrors();

        // Signed in as a browser is: the session holds the sign-in.
        $this->withSession([Auth::guard('web')->getName() => $buyer->id]);
        $props = $this->webLoadCheckout($buyer, 3)->assertOk()->viewData('page')['props'];
        $this->travel(11)->minutes();
        $this->assertTrue($this->signsIn($this->storedSession($this->browserSession)));

        return [$buyer, $props['checkoutRevision'] ?? null];
    }

    private function send(string $request, User $buyer, mixed $revision): TestResponse
    {
        if ($request === 'page') {
            return $this->webLoadCheckout($buyer, 3);
        }

        return $this->actingAs($buyer)
            ->from(route('shop.checkout.index', ['step' => 3]))
            ->post(route('shop.checkout.place-order'), array_filter([
                'payment_method_id' => $this->fixtures->paymentMethods['manual']->id,
                'expected_total' => 112000,
                'checkout_revision' => $revision,
            ], static fn (mixed $value): bool => $value !== null));
    }

    private function assertBrowserKeepsItsCookie(TestResponse $response): void
    {
        $response->assertCookieMissing((string) config('session.cookie'));
        $response->assertCookieMissing('XSRF-TOKEN');
    }

    private function assertNothingOrdered(string $request): void
    {
        if ($request === 'order') {
            $this->assertSame(0, Order::query()->count());
            $this->assertSame(10, (int) $this->product->fresh()->stock);
        }
    }
}
