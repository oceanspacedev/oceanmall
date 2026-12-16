<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Livewire\Shopper\SlideOvers\ReviewDetail;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Models\Review;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class ReviewReportApiTest extends TestCase
{
    use RefreshDatabase;

    private function publishedReview(User $author, Product $product, bool $approved = true): Review
    {
        return Review::query()->create([
            'rating' => 1,
            'title' => 'Kasar',
            'content' => 'Isi ulasan',
            'approved' => $approved,
            'is_recommended' => false,
            'reviewrateable_type' => $product->getMorphClass(),
            'reviewrateable_id' => $product->id,
            'author_type' => $author->getMorphClass(),
            'author_id' => $author->id,
        ]);
    }

    public function test_signed_in_customer_reports_a_review_and_it_leaves_the_public_list(): void
    {
        $product = Product::factory()->standard()->create(['slug' => 'dilaporkan', 'published_at' => now()->subDay()]);
        $author = User::factory()->create(['first_name' => 'Budi', 'last_name' => 'Santoso']);
        $review = $this->publishedReview($author, $product);

        $this->getJson('/api/v1/catalog/products/dilaporkan')
            ->assertOk()
            ->assertJsonPath('data.reviews.count', 1)
            ->assertJsonPath('data.reviews.items.0.author_name', 'Budi S.');

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/v1/catalog/reviews/{$review->id}/report", ['reason' => 'Kata kasar'])
            ->assertOk();

        $this->assertFalse((bool) $review->fresh()->approved);
        $this->assertDatabaseHas('review_reports', ['review_id' => $review->id, 'reason' => 'Kata kasar']);

        $this->getJson('/api/v1/catalog/products/dilaporkan')
            ->assertOk()
            ->assertJsonPath('data.reviews.count', 0);
    }

    /**
     * The report's foreign key reads the review with a shared lock on
     * MySQL. Two customers reporting one review at once each held it and
     * then each waited for the other to hide the review (error 1213, a 500
     * for one of them; replayed by hand with two sessions). The review row
     * is locked before the report is written, so the second waits there.
     *
     * @return iterable<string, array{0: bool}>
     */
    public static function surfaces(): iterable
    {
        yield 'app' => [false];
        yield 'web' => [true];
    }

    #[DataProvider('surfaces')]
    public function test_a_report_locks_the_review_before_it_writes(bool $web): void
    {
        $product = Product::factory()->standard()->create(['slug' => 'dilaporkan', 'published_at' => now()->subDay()]);
        $review = $this->publishedReview(User::factory()->create(), $product);
        $reporter = User::factory()->create();

        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (preg_match('/"(review_reports|'.shopper_table('reviews').')"/', $query->sql) === 1 && ! str_starts_with($query->sql, 'select *')) {
                $statements[] = strtok($query->sql, ' ').' '.(str_contains($query->sql, '"review_reports"') ? 'review_reports' : 'reviews').(str_ends_with($query->sql, ' for update') ? ' for update' : '');
            }
        });

        if ($web) {
            $this->actingAs($reporter)->post(route('shop.reviews.report', $review), ['reason' => 'Kata kasar'])->assertSessionHasNoErrors();
        } else {
            Sanctum::actingAs($reporter);
            $this->postJson("/api/v1/catalog/reviews/{$review->id}/report", ['reason' => 'Kata kasar'])->assertOk();
        }

        $lock = DB::getDriverName() === 'sqlite' ? '' : ' for update';

        $this->assertSame(['select reviews'.$lock, 'insert review_reports', 'update reviews'], $statements);
        $this->assertFalse((bool) $review->fresh()->approved);
    }

    public function test_reporting_twice_is_harmless(): void
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $review = $this->publishedReview(User::factory()->create(), $product);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/v1/catalog/reviews/{$review->id}/report")->assertOk();
        $this->postJson("/api/v1/catalog/reviews/{$review->id}/report")->assertOk();

        $this->assertSame(1, DB::table('review_reports')->where('review_id', $review->id)->count());
    }

    public function test_a_pending_or_missing_review_reveals_nothing(): void
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $pending = $this->publishedReview(User::factory()->create(), $product, approved: false);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/v1/catalog/reviews/{$pending->id}/report")->assertOk();
        $this->postJson('/api/v1/catalog/reviews/999999/report')->assertOk();

        $this->assertSame(0, DB::table('review_reports')->count());
    }

    public function test_reporting_needs_an_account(): void
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $review = $this->publishedReview(User::factory()->create(), $product);

        $this->postJson("/api/v1/catalog/reviews/{$review->id}/report")->assertUnauthorized();
        $this->assertTrue((bool) $review->fresh()->approved);
    }

    public function test_reviewer_without_a_last_name_is_shown_by_first_name_only(): void
    {
        $product = Product::factory()->standard()->create(['slug' => 'tanpa-nama-belakang', 'published_at' => now()->subDay()]);
        $author = User::factory()->create(['first_name' => 'Wulan', 'last_name' => '']);
        $this->publishedReview($author, $product);

        $this->getJson('/api/v1/catalog/products/tanpa-nama-belakang')
            ->assertJsonPath('data.reviews.items.0.author_name', 'Wulan');
    }

    public function test_same_reporter_cannot_rehide_review_after_moderator_reapproves_and_cpanel_shows_reports(): void
    {
        $this->configureShopperCpanel();

        Permission::query()->firstOrCreate(['name' => 'browse_reviews', 'guard_name' => 'web']);
        Permission::query()->firstOrCreate(['name' => 'edit_reviews', 'guard_name' => 'web']);

        $moderator = User::factory()->create();
        $moderator->givePermissionTo(['browse_reviews', 'edit_reviews']);

        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $review = $this->publishedReview(User::factory()->create(), $product);
        $reporter = User::factory()->create(['first_name' => 'Andi', 'last_name' => 'Wijaya']);

        Sanctum::actingAs($reporter);
        $this->postJson("/api/v1/catalog/reviews/{$review->id}/report", ['reason' => 'Spam iklan'])
            ->assertOk();
        $this->assertFalse((bool) $review->fresh()->approved);

        $review->refresh()->forceFill(['approved' => true])->save();
        $this->assertTrue((bool) $review->fresh()->approved);

        Sanctum::actingAs($reporter);
        $this->postJson("/api/v1/catalog/reviews/{$review->id}/report", ['reason' => 'Spam iklan'])
            ->assertOk();

        $this->assertTrue((bool) $review->fresh()->approved);
        $this->assertSame(1, DB::table('review_reports')->where('review_id', $review->id)->count());

        Livewire::actingAs($moderator)
            ->test(ReviewDetail::class, ['review' => $review->fresh()])
            ->assertSee('Spam iklan')
            ->assertSee('Andi Wijaya');
    }
}
