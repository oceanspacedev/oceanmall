<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Shopper\Core\Models\Order;

/**
 * The answer of a customer route whose record was not found: the same 404 as
 * a record of another customer (the controllers answer that with abort(404)).
 *
 * An order link from before the order's code (a numeric {order} in sent mails,
 * stored notifications, tracking URLs and provider return URLs) of the
 * signed-in customer's own order goes to the same route with the code
 * instead: 302 for GET, 307 otherwise, so a page opened before the deploy
 * still posts. A code that resolved never redirects: a later parameter was
 * the missing record.
 */
final class CustomerRecordMissing
{
    public static function answer(Request $request, ModelNotFoundException $exception): RedirectResponse
    {
        $route = $request->route();
        // Within bigint, or the database is never asked.
        $id = filter_var($route->originalParameter('order'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $order = $id === false ? null : Order::query()
            ->whereKey($id)
            ->where('customer_id', $request->user()?->getAuthIdentifier())
            ->first();

        abort_unless($order instanceof Order && filled($order->public_id), 404);

        $url = route($route->getName(), ['order' => $order->public_id] + $route->originalParameters());
        $query = $request->getQueryString();

        return redirect()->to(
            $query === null ? $url : $url.'?'.$query,
            $request->isMethod('GET') || $request->isMethod('HEAD') ? 302 : 307,
        );
    }
}
