<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/** sitemap.xml: the storefront entry pages plus every published product and enabled category. */
final class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        $entry = static fn (string $loc, ?string $updatedAt = null): array => [
            'loc' => $loc,
            'lastmod' => $updatedAt !== null ? Carbon::parse($updatedAt)->toAtomString() : null,
        ];

        $urls = [
            $entry(route('home')),
            $entry(route('shop.index')),
            $entry(route('shop.categories')),
            ...Category::query()->scopes('enabled')->orderBy('id')->toBase()->get(['slug', 'updated_at'])
                ->map(static fn (object $category): array => $entry(route('shop.category', $category->slug), $category->updated_at)),
            // The publish scope compares dates only; a product scheduled for later today is still a 404.
            ...Product::query()->scopes('publish')->where('published_at', '<=', now())->orderBy('id')->toBase()->get(['slug', 'updated_at'])
                ->map(static fn (object $product): array => $entry(route('shop.product', $product->slug), $product->updated_at)),
        ];

        return response('<?xml version="1.0" encoding="UTF-8"?>'."\n".view('sitemap', ['urls' => $urls])->render())
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
