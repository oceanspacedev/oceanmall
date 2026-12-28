<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A form sent too often. Inertia shows any answer that is not a page in a
 * dialog over the form: the buyer read a bare "429 Too Many Requests".
 */
final class ThrottledFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'throttle:1,1'])->match(['get', 'post'], '/_throttled', static fn () => back());
    }

    public function test_a_page_form_goes_back_with_a_message(): void
    {
        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia', 'true')->withHeader('X-Inertia-Version', file_exists($manifest) ? (string) hash_file('xxh128', $manifest) : '');
        $this->from(route('shop.cart'))->post('/_throttled');

        $this->from(route('shop.cart'))->post('/_throttled')
            ->assertStatus(303)
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors('throttle');

        $this->flushHeaders()->get(route('shop.cart'))
            ->assertInertia(fn (Assert $page): Assert => $page->hasFlash('toast', ['type' => 'error', 'message' => 'Terlalu banyak percobaan. Coba lagi dalam 60 detik.']));
    }

    public function test_any_other_request_still_reads_429(): void
    {
        $this->post('/_throttled');
        $this->post('/_throttled')->assertTooManyRequests();
        $this->postJson('/_throttled')->assertTooManyRequests();
        $this->withHeader('X-Inertia', 'true')->get('/_throttled')->assertTooManyRequests();
    }
}
