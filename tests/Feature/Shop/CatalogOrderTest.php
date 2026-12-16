<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CatalogOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_latest_sort_breaks_created_at_ties_by_newest_id_on_web_and_api(): void
    {
        $createdAt = now()->subDay();
        $ids = collect(range(1, 25))->map(fn (int $n): int => Product::factory()->standard()->create([
            'name' => "Produk {$n}",
            'slug' => "produk-{$n}",
            'published_at' => now()->subWeek(),
            'created_at' => $createdAt,
        ])->id);
        $expected = $ids->sortDesc()->values()->all();

        $web = [];
        foreach ([1, 2] as $page) {
            $this->get(route('shop.index', ['sort' => 'latest', 'page' => $page]))
                ->assertOk()
                ->assertInertia(function ($inertia) use (&$web): void {
                    $web = [...$web, ...array_column($inertia->toArray()['props']['products']['data'], 'id')];
                });
        }

        $api = [];
        foreach ([1, 2] as $page) {
            $api = [...$api, ...array_column(
                $this->getJson("/api/v1/catalog/products?sort=latest&page={$page}")->assertOk()->json('data'),
                'id',
            )];
        }

        $this->assertSame($expected, $web);
        $this->assertSame($expected, $api);
    }

    public function test_search_lists_name_matches_first_then_by_name(): void
    {
        $skuOnly = Product::factory()->standard()->create([
            'name' => 'Charger Cepat',
            'slug' => 'charger-cepat',
            'sku' => 'OCEAN-CHG-1',
            'published_at' => now()->subDay(),
        ]);
        $tee = Product::factory()->standard()->create([
            'name' => 'Ocean Tee',
            'slug' => 'ocean-tee',
            'published_at' => now()->subDay(),
        ]);
        $bottle = Product::factory()->standard()->create([
            'name' => 'Botol Ocean',
            'slug' => 'botol-ocean',
            'published_at' => now()->subDay(),
        ]);

        $this->get(route('shop.search', ['q' => 'ocean']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('products.data.0.id', $bottle->id)
                ->where('products.data.1.id', $tee->id)
                ->where('products.data.2.id', $skuOnly->id));
    }
}
