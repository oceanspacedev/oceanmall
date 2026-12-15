<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class FooterMobileAppLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $manifest = public_path('build/manifest.json');
        $this->withHeader(
            'X-Inertia-Version',
            file_exists($manifest) ? hash_file('xxh128', $manifest) : '',
        );
    }

    public function test_store_links_from_the_environment_are_shared_with_the_storefront(): void
    {
        config([
            'app.mobile_apps.play_store' => 'https://play.google.com/store/apps/details?id=id.co.oceanspace.mall',
            'app.mobile_apps.app_store' => 'https://apps.apple.com/id/app/oceanmall/id1234567890',
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shop.mobile_apps.play_store', 'https://play.google.com/store/apps/details?id=id.co.oceanspace.mall')
                ->where('shop.mobile_apps.app_store', 'https://apps.apple.com/id/app/oceanmall/id1234567890'));
    }

    public function test_empty_links_are_shared_as_null_so_the_badges_stay_hidden(): void
    {
        config([
            'app.mobile_apps.play_store' => '',
            'app.mobile_apps.app_store' => null,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shop.mobile_apps.play_store', null)
                ->where('shop.mobile_apps.app_store', null));
    }

    public function test_a_link_that_is_not_http_is_never_shared(): void
    {
        config([
            'app.mobile_apps.play_store' => 'javascript:alert(1)',
            'app.mobile_apps.app_store' => 'not-a-url',
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shop.mobile_apps.play_store', null)
                ->where('shop.mobile_apps.app_store', null));
    }
}
