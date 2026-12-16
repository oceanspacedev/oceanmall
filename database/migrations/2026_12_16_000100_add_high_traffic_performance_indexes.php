<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds missing composite, lookup, and foreign-key indexes uncovered by full
 * backend route profiling and stress testing across Storefront, Mobile API v1,
 * Cart/Checkout, Auth, Webhooks, and Cpanel/Warehouse queries.
 *
 * Portable across SQLite, MySQL (InnoDB), and PostgreSQL; adds PostgreSQL
 * functional/partial indexes for `lower(email)`, `lower(code)`, and open guest
 * cart metadata keys when running on pgsql.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->indexes() as $table => $definitions) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table, $definitions): void {
                foreach ($definitions as $name => $columns) {
                    if (! Schema::hasIndex($table, $name) && ! Schema::hasIndex($table, $columns)) {
                        $blueprint->index($columns, $name);
                    }
                }
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            $carts = shopper_table('carts');
            $discounts = shopper_table('discounts');

            DB::statement('CREATE INDEX IF NOT EXISTS idx_users_lower_email ON users (lower(email))');
            DB::statement("CREATE INDEX IF NOT EXISTS idx_sh_discounts_lower_code ON \"{$discounts}\" (lower(code))");
            DB::statement("CREATE INDEX IF NOT EXISTS idx_sh_carts_open_session_key ON \"{$carts}\" ((metadata->>'session_key')) WHERE customer_id IS NULL AND completed_at IS NULL");
            DB::statement("CREATE INDEX IF NOT EXISTS idx_sh_carts_open_guest_token ON \"{$carts}\" ((metadata->>'guest_token')) WHERE customer_id IS NULL AND completed_at IS NULL");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS idx_users_lower_email');
            DB::statement('DROP INDEX IF EXISTS idx_sh_discounts_lower_code');
            DB::statement('DROP INDEX IF EXISTS idx_sh_carts_open_session_key');
            DB::statement('DROP INDEX IF EXISTS idx_sh_carts_open_guest_token');
        }

        foreach ($this->indexes() as $table => $definitions) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach (array_keys($definitions) as $name) {
                if (! Schema::hasIndex($table, $name)) {
                    continue;
                }

                try {
                    Schema::table($table, static function (Blueprint $blueprint) use ($name): void {
                        $blueprint->dropIndex($name);
                    });
                } catch (QueryException $e) {
                    // MySQL InnoDB error 1553: an existing FK adopted this index.
                    if (! str_contains($e->getMessage(), '1553')) {
                        throw $e;
                    }
                }
            }
        }
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    private function indexes(): array
    {
        return [
            shopper_table('orders') => [
                'idx_orders_number' => ['number'],
                'idx_orders_customer_created' => ['customer_id', 'created_at'],
                'idx_orders_pay_status_ship' => ['payment_status', 'status', 'shipping_status'],
            ],
            shopper_table('carts') => [
                'idx_carts_customer_open' => ['customer_id', 'completed_at', 'id'],
                'idx_carts_completed_updated' => ['completed_at', 'updated_at'],
            ],
            shopper_table('cart_lines') => [
                'idx_cart_lines_cart_purchasable' => ['cart_id', 'purchasable_type', 'purchasable_id'],
            ],
            shopper_table('countries') => [
                'idx_countries_cca2' => ['cca2'],
            ],
            'notifications' => [
                'idx_notifications_notifiable_read' => ['notifiable_type', 'notifiable_id', 'read_at'],
                'idx_notifications_notifiable_created' => ['notifiable_type', 'notifiable_id', 'created_at'],
            ],
            shopper_table('products') => [
                'idx_products_publish' => ['is_visible', 'deleted_at', 'published_at', 'id'],
                'idx_products_featured' => ['is_visible', 'featured', 'deleted_at', 'updated_at'],
                'idx_products_visible_created' => ['is_visible', 'deleted_at', 'created_at'],
            ],
            shopper_table('inventory_histories') => [
                'idx_inv_hist_stock_inv_created' => ['stockable_type', 'stockable_id', 'inventory_id', 'created_at'],
            ],
            shopper_table('prices') => [
                'idx_prices_priceable_currency' => ['priceable_type', 'priceable_id', 'currency_id'],
                'idx_prices_currency_compare' => ['currency_id', 'compare_amount', 'amount'],
            ],
            shopper_table('reviews') => [
                'idx_reviews_target_approved' => ['reviewrateable_type', 'reviewrateable_id', 'approved', 'rating', 'created_at'],
                'idx_reviews_target_author' => ['reviewrateable_type', 'reviewrateable_id', 'author_type', 'author_id'],
            ],
            shopper_table('payment_transactions') => [
                'idx_pay_tx_order_driver_status' => ['order_id', 'driver', 'status'],
                'idx_pay_tx_driver_ref' => ['driver', 'reference'],
            ],
            shopper_table('user_addresses') => [
                'idx_user_addr_ship_default' => ['user_id', 'shipping_default', 'updated_at'],
            ],
            shopper_table('categories') => [
                'idx_categories_enabled_parent_pos' => ['is_enabled', 'parent_id', 'position'],
            ],
            shopper_table('brands') => [
                'idx_brands_enabled_pos' => ['is_enabled', 'position'],
            ],
            shopper_table('collections') => [
                'idx_collections_published_at' => ['published_at'],
            ],
            shopper_table('carriers') => [
                'idx_carriers_driver_enabled' => ['driver', 'is_enabled'],
            ],
            shopper_table('carrier_options') => [
                'idx_carrier_opts_enabled_zone' => ['is_enabled', 'zone_id'],
                'idx_carrier_opts_carrier_id' => ['carrier_id'],
            ],
            shopper_table('payment_methods') => [
                'idx_pay_methods_enabled_id' => ['is_enabled', 'id'],
            ],
            shopper_table('product_has_relations') => [
                'idx_prod_rel_morph_prod' => ['productable_type', 'productable_id', 'product_id'],
            ],
            shopper_table('order_shipping') => [
                'idx_order_shipping_tracking' => ['tracking_number'],
            ],
            'order_shipments' => [
                'idx_order_shipments_awb' => ['awb'],
                'idx_order_shipments_tracking' => ['tracking_number'],
                'idx_order_shipments_driver_status' => ['driver', 'status', 'id'],
            ],
            'order_shipment_lines' => [
                'idx_order_shipment_lines_shipment' => ['order_shipment_id'],
            ],
            'order_payment_proofs' => [
                'idx_order_payment_proofs_order' => ['order_id'],
                'idx_order_payment_proofs_user' => ['user_id'],
            ],
            'order_return_requests' => [
                'idx_order_return_requests_order' => ['order_id'],
                'idx_order_return_requests_user' => ['user_id'],
            ],
            'order_notes' => [
                'idx_order_notes_order_created' => ['order_id', 'created_at'],
            ],
            'payment_disputes' => [
                'idx_payment_disputes_order' => ['order_id'],
            ],
            'discount_redemptions' => [
                'idx_discount_redemptions_order' => ['order_id'],
                'idx_discount_redemptions_active' => ['discount_id', 'email_hash', 'released_at'],
            ],
            'payment_claims' => [
                'idx_payment_claims_order' => ['order_id'],
            ],
            'jobs' => [
                'idx_jobs_queue_reserved_avail' => ['queue', 'reserved_at', 'available_at'],
            ],
        ];
    }
};
