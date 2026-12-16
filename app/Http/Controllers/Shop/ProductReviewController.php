<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Actions\Product\AddProductReviewAction;
use App\Actions\Product\CustomerPurchasedProduct;
use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Shopper\Core\Models\Review;

final class ProductReviewController extends Controller
{
    public function store(
        Request $request,
        Product $product,
        CustomerPurchasedProduct $purchased,
        AddProductReviewAction $addReview,
    ): RedirectResponse {
        abort_unless($product->isPublished(), 404);

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:120'],
            'content' => ['nullable', 'string', 'max:2000'],
            'is_recommended' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        if (! $purchased->handle($user, $product)) {
            return back()->withErrors([
                'review' => 'Hanya pembeli yang sudah menerima pesanan yang dapat menulis ulasan.',
            ]);
        }

        $inserted = Cache::lock("review:{$product->id}:{$user->getAuthIdentifier()}", 10)
            ->block(5, static function () use ($purchased, $addReview, $product, $user, $data): bool {
                if ($purchased->alreadyReviewed($user, $product)) {
                    return false;
                }

                $addReview->execute($product, [
                    'rating' => (int) $data['rating'],
                    'title' => $data['title'] ?? null,
                    'content' => $data['content'] ?? null,
                    'is_recommended' => (bool) ($data['is_recommended'] ?? ((int) $data['rating'] >= 3)),
                ], $user);

                return true;
            });

        if (! $inserted) {
            return back()->withErrors([
                'review' => 'Kamu sudah menulis ulasan untuk produk ini.',
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Ulasan terkirim dan menunggu moderasi.',
        ]);

        return back()->with('success', 'Ulasan terkirim dan menunggu moderasi.');
    }

    public function report(Request $request, Review $review): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:200'],
        ]);

        abort_unless($review->reviewrateable_type === (new Product)->getMorphClass(), 404);

        $userId = (int) $request->user()->getAuthIdentifier();

        DB::transaction(function () use ($review, $userId, $data): void {
            // The review first: see Api\V1\ReviewReportController.
            $review->newQueryWithoutScopes()->whereKey($review->getKey())->lockForUpdate()->value($review->getKeyName());

            $inserted = DB::table('review_reports')->insertOrIgnore([
                'review_id' => $review->id,
                'user_id' => $userId,
                'reason' => $data['reason'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted > 0 && $review->approved) {
                $review->forceFill(['approved' => false])->save();
            }
        });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Terima kasih, laporan ulasan sudah kami terima.',
        ]);

        return back()->with('success', 'Terima kasih, laporan ulasan sudah kami terima.');
    }
}
