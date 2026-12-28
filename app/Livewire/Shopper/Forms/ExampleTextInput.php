<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Forms;

use Filament\Forms\Components\TextInput;

/**
 * Filament's text field with Shopper's examples from other countries written for this store. Bound in
 * place of the field itself (AppServiceProvider): the examples stand in some twenty forms of Shopper.
 */
class ExampleTextInput extends TextInput
{
    private const array EXAMPLES = [
        '10' => 'Misalnya 100',
        '-10 or -5 or 50, etc' => 'Misalnya 50 atau -10',
        '22 Rue Rond-Point Déido, 00237 Douala' => 'Gudang Cirebon',
        'AF' => 'ID',
        'Africa' => 'Indonesia',
        'Akwa Avenue 34' => 'Jl. Contoh No. 12',
        'Akwa Avenue 34...' => 'Jl. Contoh No. 12',
        'Apple, Nike, Samsung...' => 'Rapa, Samsung, Xiaomi',
        'California, Île-de-France...' => 'Jawa Barat',
        'CMR_SUMMER_900' => 'HEMAT10',
        'Create Blog posts' => 'Kelola artikel',
        'create_post, manage_articles, etc' => 'manage_articles',
        'e.g. 1Z999AA10123456784' => 'JP1234567890',
        'https://facebook.com/laravelshopper' => 'https://facebook.com/namatoko',
        'https://instagram.com/laravelshopper' => 'https://instagram.com/namatoko',
        'https://laravelshopper.dev' => 'https://contoh.com',
        'https://twitter.com/laravelshopper' => 'https://twitter.com/namatoko',
        'https://www.ups.com' => 'https://www.jne.co.id',
        'https://your-tracking-url.com' => 'https://contoh.com/lacak',
        'manager' => 'kasir',
        'Manager' => 'Kasir',
        'Model Y, Model S (Eg. for Tesla)' => 'Hitam / iPhone 17',
        'My value' => 'Hitam',
        'NotchPay' => 'Transfer Bank BCA',
        'Reduced VAT, Zero-rated...' => 'PPN dibebaskan',
        'ShopStation LLC' => 'PT Contoh Sejahtera',
        'SHP-XXXXX' => 'ORD-20261217-000129',
        'Standard option...' => 'Reguler',
        'Summers Collections, Christmas promotions...' => 'Promo Ramadan, Aksesori iPhone',
        'Table set' => 'Charger 20W',
        'table-set' => 'charger-20w',
        'tags, shipments, reviews…' => 'pesanan, ulasan',
        'UPS, FedEx, DHL...' => 'JNE, J&T Express, SiCepat',
        'US-CA, FR-IDF, GB-ENG...' => 'ID-JB',
        'VAT 20%, Sales Tax...' => 'PPN 11%',
        'VAT20, GST...' => 'PPN11',
        'VAT5, ZERO...' => 'PPN0',
        'White House' => 'Gudang Cirebon',
        'Women, Baby Shoes, MacBook...' => 'Charger, Kabel Data, Casing',
        'your@shopper.store' => 'toko@contoh.com',
    ];

    public function getPlaceholder(): ?string
    {
        $placeholder = parent::getPlaceholder();

        return self::EXAMPLES[$placeholder] ?? $placeholder;
    }
}
