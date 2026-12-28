<?php

declare(strict_types=1);

namespace Tests\Feature\Storage;

use App\Actions\Account\SubmitReturnRequest;
use App\Actions\Account\UploadPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\User;
use App\Support\StorageDisk;
use Aws\S3\S3Client;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class S3StatelessStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_storage_disk_defaults_resolve_to_local_and_public_in_testing(): void
    {
        $this->assertSame('local', config('filesystems.default'));
        $this->assertSame('public', StorageDisk::media());
        $this->assertSame('local', StorageDisk::private());
        $this->assertSame('local', StorageDisk::temporaryUpload());
    }

    public function test_storage_disk_routes_all_roles_to_s3_when_configured_for_stateless_scaling(): void
    {
        config()->set('filesystems.default', 's3');
        config()->set('filesystems.private_disk', 's3_private');
        config()->set('shopper.media.storage.disk_name', 's3');
        config()->set('livewire.temporary_file_upload.disk', 's3_private');

        $this->assertSame('s3', StorageDisk::media());
        $this->assertSame('s3_private', StorageDisk::private());
        $this->assertSame('s3_private', StorageDisk::temporaryUpload());
        $this->assertTrue(StorageDisk::isS3(StorageDisk::media()));
        $this->assertTrue(StorageDisk::isS3(StorageDisk::private()));
        $this->assertTrue(StorageDisk::isS3(StorageDisk::temporaryUpload()));
        $this->assertFalse(StorageDisk::isLocal(StorageDisk::media()));
        $this->assertFalse(StorageDisk::isLocal(StorageDisk::private()));
    }

    public function test_s3_driver_strips_acl_on_put_and_presigned_urls_when_disable_acl_is_enabled(): void
    {
        config()->set('filesystems.disks.s3_r2_test', [
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'region' => 'auto',
            'bucket' => 'oceanmall-r2-test',
            'endpoint' => 'https://example.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => false,
            'disable_acl' => true,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
        ]);

        /** @var AwsS3V3Adapter $disk */
        $disk = Storage::disk('s3_r2_test');
        $this->assertInstanceOf(AwsS3V3Adapter::class, $disk);

        $client = $disk->getClient();
        $this->assertInstanceOf(S3Client::class, $client);

        $command = $client->getCommand('PutObject', [
            'Bucket' => 'oceanmall-r2-test',
            'Key' => 'livewire-tmp/sample.jpg',
            'Body' => 'image-bytes',
            'ACL' => 'public-read',
        ]);

        // Presigned PUT (used by Livewire direct S3 upload) must carry no x-amz-acl.
        $presigned = $client->createPresignedRequest($command, '+5 minutes');
        $this->assertFalse($presigned->hasHeader('x-amz-acl'));
        $this->assertStringNotContainsString('x-amz-acl', (string) $presigned->getUri());
    }

    public function test_s3_driver_keeps_acl_when_disable_acl_is_false(): void
    {
        config()->set('filesystems.disks.s3_acl_test', [
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'region' => 'ap-southeast-3',
            'bucket' => 'oceanmall-s3-acl',
            'disable_acl' => false,
        ]);

        /** @var AwsS3V3Adapter $disk */
        $disk = Storage::disk('s3_acl_test');
        $client = $disk->getClient();

        $command = $client->getCommand('PutObject', [
            'Bucket' => 'oceanmall-s3-acl',
            'Key' => 'products/sample.jpg',
            'Body' => 'image-bytes',
            'ACL' => 'public-read',
        ]);

        $presigned = $client->createPresignedRequest($command, '+5 minutes');
        $this->assertTrue($presigned->hasHeader('x-amz-acl'));
        $this->assertSame('public-read', $presigned->getHeaderLine('x-amz-acl'));
    }

    public function test_cpanel_filament_upload_components_follow_shopper_media_disk(): void
    {
        config()->set('shopper.media.storage.disk_name', 's3');

        $mediaUpload = SpatieMediaLibraryFileUpload::make('thumbnail');
        $regularUpload = FileUpload::make('logo');

        $this->assertSame('s3', $mediaUpload->getDiskName());
        $this->assertSame('s3', $regularUpload->getDiskName());
    }

    public function test_payment_proof_uploads_to_configured_private_disk_and_streams_for_customer_api_and_staff(): void
    {
        Storage::fake('s3_private');
        Storage::fake('local');
        config()->set('filesystems.private_disk', 's3_private');

        $customer = User::factory()->create(['email_verified_at' => now()]);
        $admin = $this->createAdminUser();
        $bankMethod = PaymentMethod::query()->create([
            'title' => 'Bank Transfer',
            'slug' => 'bank-transfer',
            'driver' => 'manual',
            'is_enabled' => true,
        ]);

        $order = Order::query()->create([
            'number' => 'ORD-S3-PROOF-1',
            'price_amount' => 150000,
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'customer_id' => $customer->id,
            'payment_method_id' => $bankMethod->id,
        ]);

        $proof = resolve(UploadPaymentProof::class)->handle(
            order: $order,
            customer: $customer,
            file: UploadedFile::fake()->image('transfer.jpg', 200, 200),
            senderName: 'Budi',
            senderBank: 'BCA',
            transferAmount: 150000,
        );

        $this->assertSame('s3_private', $proof->disk);
        Storage::disk('s3_private')->assertExists($proof->path);
        Storage::disk('local')->assertMissing($proof->path);

        // Customer web stream
        $this->actingAs($customer)
            ->get(route('account.orders.payment-proofs.show', ['order' => $order, 'proof' => $proof->id]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Customer API v1 stream
        $token = $customer->createToken('test-s3-proof')->plainTextToken;
        $this->withToken($token)
            ->get("/api/v1/orders/{$order->number}/payment-proofs/{$proof->id}")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Cpanel staff stream
        $this->actingAs($admin)
            ->get(route('shopper.orders.payment-proofs.show', ['order' => $order->id, 'proof' => $proof->id]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_return_evidence_uploads_to_configured_private_disk_and_preserves_legacy_local_fallback(): void
    {
        Storage::fake('s3_private');
        Storage::fake('local');
        config()->set('filesystems.private_disk', 's3_private');

        $customer = User::factory()->create(['email_verified_at' => now()]);
        $admin = $this->createAdminUser();

        $order = Order::query()->create([
            'number' => 'ORD-S3-RMA-1',
            'price_amount' => 200000,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
            'customer_id' => $customer->id,
        ]);

        $item = OrderItem::query()->create([
            'name' => 'Kabel Data USB-C',
            'sku' => 'SKU-RMA-1',
            'product_type' => 'product',
            'product_id' => 1,
            'quantity' => 2,
            'unit_price_amount' => 100000,
            'order_id' => $order->id,
        ]);

        $returnRequest = resolve(SubmitReturnRequest::class)->handle(
            order: $order,
            customer: $customer,
            reason: 'damaged',
            description: 'Kemasan penyok saat diterima',
            requestedItems: [['order_item_id' => $item->id, 'qty' => 1]],
            evidenceFiles: [UploadedFile::fake()->image('evidence.jpg', 300, 300)],
        );

        $this->assertSame('s3_private', $returnRequest->evidence_disk);
        $this->assertSame('s3_private', $returnRequest->evidenceDisk());
        $this->assertCount(1, (array) $returnRequest->evidence_paths);
        Storage::disk('s3_private')->assertExists($returnRequest->evidence_paths[0]);
        Storage::disk('local')->assertMissing($returnRequest->evidence_paths[0]);

        // Customer web stream reads from s3_private
        $this->actingAs($customer)
            ->get(route('account.orders.returns.evidence', ['order' => $order, 'returnRequest' => $returnRequest->id, 'index' => 0]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Cpanel staff stream reads from s3_private
        $this->actingAs($admin)
            ->get(route('shopper.orders.returns.evidence', ['order' => $order->id, 'returnRequest' => $returnRequest->id, 'index' => 0]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Legacy row with evidence_disk = null still streams from local disk seamlessly
        Storage::disk('local')->put('return-evidence/legacy/photo.jpg', 'legacy-bytes');
        $legacy = OrderReturnRequest::query()->create([
            'order_id' => $order->id,
            'user_id' => $customer->id,
            'status' => OrderReturnRequest::STATUS_REQUESTED,
            'reason' => 'wrong_item',
            'items' => [['order_item_id' => $item->id, 'qty' => 1]],
            'evidence_paths' => ['return-evidence/legacy/photo.jpg'],
            'evidence_disk' => null,
        ]);

        $this->assertSame('local', $legacy->evidenceDisk());
        $this->actingAs($admin)
            ->get(route('shopper.orders.returns.evidence', ['order' => $order->id, 'returnRequest' => $legacy->id, 'index' => 0]))
            ->assertOk();
    }

    public function test_storage_check_command_passes_write_probe_and_flags_local_in_production(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $this->artisan('storage:check', ['--write' => true])
            ->assertExitCode(0);
    }

    public function test_storage_check_fails_when_private_files_go_to_the_public_bucket(): void
    {
        $this->useS3Disks(privateBucket: 'toko-publik');
        config()->set('filesystems.private_disk', 's3');
        config()->set('livewire.temporary_file_upload.disk', 's3');

        foreach ([[], ['--write' => true]] as $options) {
            $this->artisan('storage:check', $options)
                ->expectsOutputToContain('Set AWS_PRIVATE_BUCKET')
                ->doesntExpectOutputToContain('stateless scaling ready')
                ->assertExitCode(1);
        }

        $this->assertSame([], Storage::disk('s3')->allFiles());
        Http::assertNothingSent();
    }

    public function test_storage_check_fails_when_the_private_disk_names_the_bucket_of_the_images(): void
    {
        $this->useS3Disks(privateBucket: 'toko-publik');

        $this->artisan('storage:check')
            ->expectsOutputToContain('Set AWS_PRIVATE_BUCKET')
            ->assertExitCode(1);
    }

    public function test_storage_check_passes_when_visitors_open_images_and_no_private_file(): void
    {
        $this->useS3Disks(privateBucket: 'toko-privat', visitorsOpen: ['s3']);

        $this->artisan('storage:check', ['--write' => true])
            ->expectsOutputToContain('[OK] Disk [s3] passed write/exists/read/delete probe, and visitors can open its images.')
            ->expectsOutputToContain('[OK] Disk [s3_private] passed write/exists/read/delete probe, and refuses visitors.')
            ->assertExitCode(0);

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame([], Storage::disk('s3_private')->allFiles());
    }

    public function test_storage_check_fails_when_visitors_cannot_open_images(): void
    {
        $this->useS3Disks(privateBucket: 'toko-privat', visitorsOpen: []);

        $this->artisan('storage:check', ['--write' => true])
            ->expectsOutputToContain('Visitors cannot open its images (HTTP 403')
            ->assertExitCode(1);

        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_storage_check_fails_when_visitors_can_open_private_files(): void
    {
        $this->useS3Disks(privateBucket: 'toko-privat', visitorsOpen: ['s3', 's3_private']);

        $this->artisan('storage:check', ['--write' => true])
            ->expectsOutputToContain('Anyone can open its files without login')
            ->assertExitCode(1);

        $this->assertSame([], Storage::disk('s3_private')->allFiles());
    }

    /**
     * Two S3 disks whose plain URLs answer a visitor only for the disks named in $visitorsOpen.
     *
     * @param  list<string>  $visitorsOpen
     */
    private function useS3Disks(string $privateBucket, array $visitorsOpen = []): void
    {
        config()->set('filesystems.default', 's3');
        config()->set('filesystems.private_disk', 's3_private');
        config()->set('shopper.media.storage.disk_name', 's3');
        config()->set('livewire.temporary_file_upload.disk', 's3_private');
        config()->set('filesystems.disks.s3.bucket', 'toko-publik');
        config()->set('filesystems.disks.s3_private.bucket', $privateBucket);

        Http::preventStrayRequests();

        foreach (['s3', 's3_private'] as $disk) {
            $host = 'https://'.str_replace('_', '-', $disk).'.example.com';
            Storage::fake($disk, ['url' => $host]);
            Http::fake([$host.'/*' => static fn (Request $request) => in_array($disk, $visitorsOpen, true)
                ? Http::response((string) Storage::disk($disk)->get(substr($request->url(), strlen($host) + 1)))
                : Http::response('AccessDenied', 403)]);
        }
    }

    private function createAdminUser(): User
    {
        $role = Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin', 'administrator'),
            'guard_name' => 'web',
        ]);

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole($role);

        return $admin;
    }
}
