<?php

declare(strict_types=1);

/**
 * The second session of a race replay (Tests\PostgresRaceTestCase, on
 * PostgreSQL or MySQL): a cart change in a PHP runtime of its own, so its
 * database session can wait on a row the test's session holds. Prints its
 * backend pid, then what happened, as JSON lines. Refuses any database the
 * replay may not wipe.
 *
 * Usage: php cart-race-actor.php apply-coupon <cart id> <discount id>
 *        php cart-race-actor.php remove-coupon <cart id>
 *        php cart-race-actor.php remove-line <cart id> <line id>
 *        php cart-race-actor.php save-address <cart id> <country id>   (a checkout address save)
 *        php cart-race-actor.php app-checkout <user id>     (the app's checkout page)
 *        php cart-race-actor.php login-merge <user id> <guest cart token>
 *        php cart-race-actor.php current-cart <user id>     (the app's cart, no guest token)
 *        php cart-race-actor.php place-order <user id> <payment method id>   (the app's place order)
 *        php cart-race-actor.php delete-account <user id>   (the customer deletes the account)
 *        php cart-race-actor.php buy-now <user id> <product id> <shown cart id|null> <guest cart token>   (the app's Beli sekarang)
 *        php cart-race-actor.php guest-add <product id> <guest cart token> <quantity>   (a guest's add to cart)
 *        php cart-race-actor.php guest-buy-now <product id> <guest cart token>   (a guest's Beli sekarang, no cart shown)
 *        php cart-race-actor.php web-add <product id> <session id> <quantity>   (a web guest's add to cart, in that database session)
 *        php cart-race-actor.php web-post-add <product id> <session id> <quantity>   (POST /cart from that browser session, its cookie as a browser sends it)
 *        php cart-race-actor.php web-login <session id> <email> <password>   (POST /login from that browser session)
 *        php cart-race-actor.php app-remove-coupon <user id> <shown cart id>   (the app's DELETE /api/v1/cart/coupon)
 *        php cart-race-actor.php save-bundle <variant id> <component variant id>   (staff make the variant a bundle of one of the other)
 *        php cart-race-actor.php import-bundles <csv> <fingerprint>   (staff confirm a bundle CSV checked before)
 */

use App\Actions\Account\DeleteCustomerAccount;
use App\Actions\Cart\AddToCart;
use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\ChangeCartLines;
use App\Actions\Cart\RemoveCartCoupon;
use App\Actions\Product\ImportBundles;
use App\Actions\Product\SaveBundle;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\CustomerCart;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Discount;
use Tests\PostgresRaceTestCase;
use Tests\Support\DisposablePostgres;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$refusal = $app->environment('testing')
    ? DisposablePostgres::refusal(DisposablePostgres::resolvedConnection(), getenv(DisposablePostgres::OPT_IN))
    : 'Runs only with APP_ENV=testing.';

if ($refusal !== null) {
    fwrite(STDERR, $refusal.PHP_EOL);
    exit(2);
}

Http::preventStrayRequests();
[, $action, $id] = $argv;
$subjectId = $argv[3] ?? null;

echo json_encode(['pid' => (int) DB::scalar(PostgresRaceTestCase::backendPidQuery(DB::getDriverName()))]), PHP_EOL;

try {
    $result = match ($action) {
        'app-checkout' => (static function (User $user) use ($app): array {
            Sanctum::actingAs($user);
            $response = $app->make(HttpKernel::class)->handle(Request::create('/api/v1/checkout', 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
            $cart = json_decode((string) $response->getContent(), true)['data']['cart'] ?? [];

            return ['status' => $response->getStatusCode(), 'coupon_code' => $cart['coupon_code'] ?? null, 'total' => $cart['totals']['total'] ?? null];
        })(User::query()->findOrFail($id)),
        'login-merge' => ['outcome' => resolve(CustomerCart::class)->current(User::query()->findOrFail($id), (string) $subjectId)->id],
        'current-cart' => ['outcome' => resolve(CustomerCart::class)->current(User::query()->findOrFail($id))->id],
        'delete-account' => ['outcome' => var_export(resolve(DeleteCustomerAccount::class)->handle(User::query()->findOrFail($id)), true)],
        'buy-now' => (static function (User $user) use ($app, $subjectId, $argv): array {
            Sanctum::actingAs($user);
            $shown = $argv[4] ?? 'null';
            $response = $app->make(HttpKernel::class)->handle(Request::create(
                '/api/v1/cart/buy-now',
                'POST',
                server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_CART_TOKEN' => (string) ($argv[5] ?? '')],
                content: (string) json_encode(['product_id' => (int) $subjectId, 'quantity' => 1, 'cart_id' => $shown === 'null' ? null : (int) $shown]),
            ));
            $body = json_decode((string) $response->getContent(), true);

            return ['status' => $response->getStatusCode(), 'cart_id' => $body['data']['id'] ?? null, 'message' => $body['message'] ?? null];
        })(User::query()->findOrFail($id)),
        'guest-add', 'guest-buy-now' => (static function () use ($app, $action, $id, $subjectId, $argv): array {
            $response = $app->make(HttpKernel::class)->handle(Request::create(
                $action === 'guest-add' ? '/api/v1/cart/items' : '/api/v1/cart/buy-now',
                'POST',
                server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_CART_TOKEN' => (string) $subjectId],
                content: (string) json_encode($action === 'guest-add'
                    ? ['product_id' => (int) $id, 'quantity' => (int) ($argv[4] ?? 1)]
                    : ['product_id' => (int) $id, 'quantity' => 1, 'cart_id' => null]),
            ));
            $body = json_decode((string) $response->getContent(), true);

            return ['status' => $response->getStatusCode(), 'cart_id' => $body['data']['id'] ?? null, 'message' => $body['message'] ?? null];
        })(),
        'web-add' => (static function () use ($app, $id, $subjectId, $argv): array {
            // The web storefront's add, in the browser session the test
            // opened (database sessions, as in production): the session is
            // read when the request starts and saved when it ends.
            config(['session.driver' => 'database']);
            $app['session']->forgetDrivers();
            $session = $app['session']->driver();
            $session->setId((string) $subjectId);
            $session->start();

            try {
                resolve(AddToCart::class)->handle(Product::query()->findOrFail($id), null, (int) ($argv[4] ?? 1));
            } finally {
                $session->save();
            }

            return ['status' => 200, 'cart_id' => $session->get((string) config('shopper.cart.session.key', 'shopper_cart'))];
        })(),
        'web-post-add' => (static function () use ($app, $id, $subjectId, $argv): array {
            // The storefront's add (POST /cart), sent with the browser
            // session's cookie as a browser sends it (encrypted), against
            // database sessions as in production.
            config(['session.driver' => 'database']);
            $app['session']->forgetDrivers();
            $app->forgetInstance('session.store');
            $app['auth']->forgetGuards();
            $cookie = (string) config('session.cookie');
            $encrypter = $app['encrypter'];
            $response = $app->make(HttpKernel::class)->handle(Request::create(
                '/cart',
                'POST',
                ['product_id' => (int) $id, 'quantity' => (int) ($argv[4] ?? 1)],
                cookies: [$cookie => $encrypter->encrypt(CookieValuePrefix::create($cookie, $encrypter->getKey()).$subjectId, false)],
                server: ['HTTP_ACCEPT' => 'text/html'],
            ));
            $session = $app['session']->driver();
            $errors = $session->get('errors');

            return [
                'status' => $response->getStatusCode(),
                'errors' => is_object($errors) && method_exists($errors, 'getMessages') ? $errors->getMessages() : [],
                'cart_id' => $session->get((string) config('shopper.cart.session.key', 'shopper_cart')),
            ];
        })(),
        'web-login' => (static function () use ($app, $id, $subjectId, $argv): array {
            // The storefront's sign-in (POST /login), sent with the browser
            // session's cookie as a browser sends it (encrypted), against
            // database sessions as in production.
            config(['session.driver' => 'database']);
            $app['session']->forgetDrivers();
            $app->forgetInstance('session.store');
            $app['auth']->forgetGuards();
            $cookie = (string) config('session.cookie');
            $encrypter = $app['encrypter'];
            $response = $app->make(HttpKernel::class)->handle(Request::create(
                '/login',
                'POST',
                ['email' => (string) $subjectId, 'password' => (string) ($argv[4] ?? '')],
                cookies: [$cookie => $encrypter->encrypt(CookieValuePrefix::create($cookie, $encrypter->getKey()).$id, false)],
                server: ['HTTP_ACCEPT' => 'text/html'],
            ));
            $user = auth()->user();

            return [
                'status' => $response->getStatusCode(),
                'user_id' => $user?->getKey(),
                'cart_id' => $user === null ? null : Cart::query()->where('customer_id', $user->getKey())->whereNull('completed_at')->value('id'),
                // The signed-in session the browser holds from now on.
                'session_id' => $app['session']->driver()->getId(),
            ];
        })(),
        'app-remove-coupon' => (static function (User $user) use ($app, $subjectId): array {
            Sanctum::actingAs($user);
            $response = $app->make(HttpKernel::class)->handle(Request::create(
                '/api/v1/cart/coupon',
                'DELETE',
                server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
                content: (string) json_encode(['cart_id' => (int) $subjectId]),
            ));
            $body = json_decode((string) $response->getContent(), true);

            return ['status' => $response->getStatusCode(), 'message' => $body['message'] ?? null];
        })(User::query()->findOrFail($id)),
        'save-bundle' => (static function (ProductVariant $bundle) use ($subjectId): array {
            resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => (int) $subjectId, 'quantity' => 1]]);

            return ['outcome' => 'saved'];
        })(ProductVariant::query()->findOrFail($id)),
        'import-bundles' => (static function () use ($id, $subjectId): array {
            $result = resolve(ImportBundles::class)->apply($id, (string) $subjectId, null);

            return ['applied' => $result->applied, 'cleared' => $result->cleared, 'errors' => $result->errors];
        })(),
        'place-order' => (static function (User $user) use ($app, $subjectId): array {
            Sanctum::actingAs($user);
            $response = $app->make(HttpKernel::class)->handle(Request::create(
                '/api/v1/checkout/place-order',
                'POST',
                server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
                content: (string) json_encode(['payment_method_id' => (int) $subjectId]),
            ));
            $body = json_decode((string) $response->getContent(), true);

            return ['status' => $response->getStatusCode(), 'amount' => $body['data']['amount'] ?? null, 'message' => $body['message'] ?? null];
        })(User::query()->findOrFail($id)),
        default => (static function (Cart $cart) use ($action, $subjectId): array {
            $outcome = match ($action) {
                'apply-coupon' => resolve(ApplyCartCoupon::class)->handle($cart, Discount::query()->findOrFail($subjectId)),
                'remove-coupon' => resolve(RemoveCartCoupon::class)->handle($cart),
                'remove-line' => resolve(ChangeCartLines::class)->remove($cart, (int) $subjectId),
                'save-address' => CartCheckout::saveAddress($cart, [
                    'first_name' => 'Siti', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 2',
                    'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
                    'country_id' => (int) $subjectId,
                ]),
            };

            return ['outcome' => $outcome instanceof UnitEnum ? $outcome->name : var_export($outcome, true)];
        })(Cart::query()->findOrFail($id)),
    };
} catch (QueryException $e) {
    $result = ['error' => $e::class, 'sqlstate' => (string) ($e->errorInfo[0] ?? $e->getCode()), 'message' => $e->getMessage()];
} catch (Throwable $e) {
    $result = ['error' => $e::class, 'message' => $e->getMessage()];
}

echo json_encode($result), PHP_EOL;
