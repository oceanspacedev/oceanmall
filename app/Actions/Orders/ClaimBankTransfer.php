<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Models\OrderPaymentProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\Setting;

/**
 * One bank transfer settles one order. Staff confirming a transfer (proof
 * approval, the order page's mark-paid) claim the SHA-256 of its mutation
 * reference and, for a proof, the file's SHA-256 in payment_claims. Its unique key refuses
 * a second order even when two confirmations run at once, so call this
 * inside the transaction that captures the payment, after locking the
 * order: a refused claim writes no capture and a failed capture keeps no
 * claim. COD remittance claims nothing: one courier remittance settles many
 * orders. While an upgrade waits to claim what the previous release
 * confirmed (pause()), every confirmation is refused.
 */
final class ClaimBankTransfer
{
    public const string REFERENCE = 'bank_reference';

    public const string PROOF_FILE = 'proof_file';

    public const int MAX_REFERENCE_LENGTH = 120;

    /** Shopper setting present while payments:claim-transfers has not run. */
    private const string PAUSED_SETTING = 'manual_transfer_claims_pending';

    public static function pause(): void
    {
        Setting::query()->updateOrCreate(['key' => self::PAUSED_SETTING], ['display_name' => 'Manual transfer claims pending', 'value' => true, 'locked' => true]);
    }

    public static function resume(): void
    {
        Setting::query()->where('key', self::PAUSED_SETTING)->delete();
    }

    /**
     * The staff-entered mutation reference, trimmed. Refuses one the bank
     * statement cannot match: blank, a placeholder, the order number, a
     * reference this app generates, or one longer than any mutation's.
     */
    public static function reference(?string $input, Order $order): string
    {
        $reference = trim((string) $input);
        $key = self::key($reference);
        $generated = '/^(MANUAL-|PROOF-\d+-|COD-REMIT-)?'.preg_quote(self::key((string) $order->number), '/').'$/u';

        if (mb_strlen($key) < 6 || preg_match($generated, $key) === 1) {
            throw new RuntimeException('Isi nomor referensi dari mutasi rekening (minimal 6 karakter), bukan nomor pesanan atau referensi buatan sistem.');
        }

        if (mb_strlen($reference) > self::MAX_REFERENCE_LENGTH) {
            throw new RuntimeException(sprintf('Nomor referensi mutasi paling panjang %d karakter.', self::MAX_REFERENCE_LENGTH));
        }

        return $reference;
    }

    /** "ft 123 456" and "FT123456" name one mutation. */
    public static function key(string $reference): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $reference));
    }

    /** The claimed value: whole references of any length, in a fixed-width key. */
    public static function referenceClaim(string $reference): string
    {
        return hash('sha256', self::key($reference));
    }

    public function handle(Order $order, string $reference, ?OrderPaymentProof $proof = null): void
    {
        if (Setting::query()->where('key', self::PAUSED_SETTING)->exists()) {
            throw new RuntimeException('Konfirmasi transfer manual sedang dijeda sampai pembaruan pencocokan mutasi selesai. Hubungi admin toko.');
        }

        $holder = $this->claim(self::REFERENCE, self::referenceClaim($reference), $order);

        if ($holder !== null) {
            throw new RuntimeException(sprintf(
                'Referensi mutasi %s sudah melunasi pesanan #%s. Satu mutasi bank hanya untuk satu pesanan.',
                $reference,
                $holder,
            ));
        }

        if ($proof === null) {
            return;
        }

        $holder = $this->claim(self::PROOF_FILE, self::digest($proof), $order);

        if ($holder !== null) {
            throw new RuntimeException(sprintf(
                'File bukti transfer yang sama sudah melunasi pesanan #%s. Minta pelanggan mengunggah bukti transfer pesanan ini.',
                $holder,
            ));
        }
    }

    /** Hashes a file stored before uploads were hashed; a proof whose file is gone cannot be compared, so it is refused. */
    private static function digest(OrderPaymentProof $proof): string
    {
        if ($proof->sha256 !== null) {
            return $proof->sha256;
        }

        $disk = Storage::disk($proof->disk);

        if (! $disk->exists($proof->path)) {
            throw new RuntimeException(sprintf(
                'File bukti transfer #%d tidak ditemukan sehingga tidak bisa dibandingkan dengan bukti pesanan lain. Tolak bukti ini dan minta pelanggan mengunggah ulang, atau cocokkan mutasinya lalu tandai lunas dari halaman pesanan.',
                $proof->id,
            ));
        }

        $proof->forceFill(['sha256' => hash('sha256', (string) $disk->get($proof->path))])->save();

        return $proof->sha256;
    }

    /**
     * ON CONFLICT DO NOTHING waits for a concurrent claim of the same key to
     * commit or roll back, then skips or inserts.
     *
     * @return string|null the number of another order that holds the claim
     */
    private function claim(string $kind, string $value, Order $order): ?string
    {
        $claimed = DB::table('payment_claims')->insertOrIgnore([
            'kind' => $kind,
            'value' => $value,
            'order_id' => $order->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($claimed === 1) {
            return null;
        }

        $holder = (int) DB::table('payment_claims')->where('kind', $kind)->where('value', $value)->value('order_id');

        return $holder === (int) $order->id ? null : (string) Order::query()->whereKey($holder)->value('number');
    }
}
