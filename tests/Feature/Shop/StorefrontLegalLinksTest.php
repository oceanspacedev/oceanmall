<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Shopper\Core\Models\Setting;
use Tests\TestCase;

final class StorefrontLegalLinksTest extends TestCase
{
    use RefreshDatabase;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = tempnam(sys_get_temp_dir(), 'legal');
        config(['support.legal_source' => $this->source, 'support.email' => 'halo@oceanmall.test']);
    }

    protected function tearDown(): void
    {
        @unlink($this->source);

        parent::tearDown();
    }

    private function writeSource(bool $draft): void
    {
        $section = static fn (string $heading): array => ['heading' => $heading, 'body' => 'Isi bagian.'];

        file_put_contents($this->source, json_encode(['draft' => $draft, 'docs' => [
            'syarat-ketentuan' => [
                'title' => 'Syarat & Ketentuan',
                'updated' => '2026-10-14',
                'sections' => [$section('1. Tentang OceanMall'), $section('6. Pembatalan, pengembalian, dan garansi')],
            ],
            'kebijakan-privasi' => [
                'title' => 'Kebijakan Privasi',
                'updated' => '2026-10-14',
                'sections' => [$section('1. Data yang kami kumpulkan')],
            ],
        ]]));
    }

    public function test_storefront_links_the_published_legal_pages_and_the_return_policy_section(): void
    {
        $this->writeSource(draft: false);
        $terms = url('/legal/syarat-ketentuan');

        $this->get(route('register'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('shop.legal.terms', $terms)
                ->where('shop.legal.privacy', url('/legal/kebijakan-privasi'))
                ->where('shop.legal.returns', $terms.'#6-pembatalan-pengembalian-dan-garansi')
                ->where('shop.legal.support', url('/bantuan')));

        $this->get($terms)
            ->assertOk()
            ->assertSee('id="6-pembatalan-pengembalian-dan-garansi"', false);
    }

    public function test_no_legal_links_while_the_pages_answer_404(): void
    {
        $this->writeSource(draft: true);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('shop.legal', null));
        $this->get('/legal/syarat-ketentuan')->assertNotFound();
    }

    public function test_footer_names_the_seller_from_the_store_settings(): void
    {
        foreach ([
            'name' => 'OceanMall',
            'legal_name' => 'CV Top Selular',
            'street_address' => 'Jl. Tuparev No. 109F',
            'city' => 'Cirebon',
            'postal_code' => '45153',
            'email' => 'toko@oceanmall.test',
            'phone_number' => '0231 123456',
        ] as $key => $value) {
            Setting::query()->create(['key' => $key, 'value' => $value, 'display_name' => $key, 'locked' => true]);
        }

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('shop.seller', [
                'name' => 'OceanMall',
                'legal_name' => 'CV Top Selular',
                'address' => 'Jl. Tuparev No. 109F, Cirebon, 45153',
                'email' => 'toko@oceanmall.test',
                'phone' => '0231 123456',
            ]));
    }
}
