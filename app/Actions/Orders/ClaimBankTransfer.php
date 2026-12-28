<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Models\OrderPaymentProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Shopper\Core\Models\Order;

/**
 * One bank transfer settles one order. Staff confirming a transfer (proof
 * approval, the order page's mark-paid) claim the SHA-256 of its mutation
 * reference (referenceClaims()) and, for a proof, the file's SHA-256 in
 * payment_claims. Its unique key refuses
 * a second order even when two confirmations run at once, so call this
 * inside the transaction that captures the payment, after locking the
 * order: a refused claim writes no capture and a failed capture keeps no
 * claim. A claim outlives its order. COD remittance claims nothing: one
 * courier remittance settles many orders.
 */
final class ClaimBankTransfer
{
    public const string REFERENCE = 'bank_reference';

    public const string PROOF_FILE = 'proof_file';

    public const int MAX_REFERENCE_LENGTH = 120;

    /**
     * The staff-entered mutation reference, trimmed. Refuses one the bank
     * statement cannot match: blank, a placeholder, the order number, a
     * reference this app generates, or one longer than any mutation's.
     */
    public static function reference(?string $input, Order $order): string
    {
        $reference = trim((string) $input);
        $key = self::key($reference);
        $previous = $order->getAttribute('renumbered_from');
        $orderNumbers = array_values(array_unique(array_filter(
            [(string) $order->number, is_string($previous) ? $previous : ''],
            static fn (string $number): bool => $number !== '',
        )));
        $matchesGenerated = false;
        foreach ($orderNumbers as $orderNumber) {
            $generated = '/^(MANUAL|PROOF\d+|CODREMIT)?'.preg_quote(self::key($orderNumber), '/').'$/u';
            if (preg_match($generated, $key) === 1) {
                $matchesGenerated = true;
                break;
            }
        }

        if (mb_strlen($key) < 6 || $matchesGenerated) {
            throw new RuntimeException('Isi nomor referensi dari mutasi rekening (minimal 6 karakter), bukan nomor pesanan atau referensi buatan sistem.');
        }

        if (mb_strlen($reference) > self::MAX_REFERENCE_LENGTH) {
            throw new RuntimeException(sprintf('Nomor referensi mutasi paling panjang %d karakter.', self::MAX_REFERENCE_LENGTH));
        }

        return $reference;
    }

    /** "ft 123-456", "FT.123.456" and "FT123456" name one mutation: only letters and digits count. */
    public static function key(string $reference): string
    {
        return mb_strtoupper((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $reference));
    }

    /** The claimed value: whole references of any length, in a fixed-width key. */
    public static function referenceClaim(string $reference): string
    {
        return hash('sha256', self::key($reference));
    }

    /**
     * What a confirmation claims, referenceClaim() first so two confirmations
     * of one mutation meet at their first claim. Releases before punctuation
     * stopped counting claimed the reference with only its spaces dropped: a
     * transfer one of them confirmed beside this release is refused by that
     * claim too (2026_12_25_000100 claimed the transfers confirmed before).
     *
     * @return list<string>
     */
    private static function referenceClaims(string $reference): array
    {
        return array_values(array_unique([
            self::referenceClaim($reference),
            hash('sha256', mb_strtoupper((string) preg_replace('/\s+/u', '', $reference))),
        ]));
    }

    public function handle(Order $order, string $reference, ?OrderPaymentProof $proof = null): void
    {
        foreach (self::referenceClaims($reference) as $claim) {
            $holder = $this->claim(self::REFERENCE, $claim, $order);

            if ($holder !== null) {
                throw new RuntimeException(sprintf(
                    'Referensi mutasi %s sudah melunasi pesanan %s. Satu mutasi bank hanya untuk satu pesanan.',
                    $reference,
                    $holder,
                ));
            }
        }

        if ($proof === null) {
            return;
        }

        $holder = $this->claim(self::PROOF_FILE, self::digest($proof), $order);

        if ($holder !== null) {
            throw new RuntimeException(sprintf(
                'File bukti transfer yang sama sudah melunasi pesanan %s. Minta pelanggan mengunggah bukti transfer pesanan ini.',
                $holder,
            ));
        }
    }

    /** The SHA-256 of a proof's file; null when the file is gone, unreadable or empty: a failed read is no digest. */
    public static function fileDigest(OrderPaymentProof $proof): ?string
    {
        $bytes = Storage::disk($proof->disk)->get($proof->path);

        return is_string($bytes) && $bytes !== '' ? hash('sha256', $bytes) : null;
    }

    /**
     * The digest of the proof's bytes as they are now. A file that cannot be read cannot be compared
     * (refused), and a file whose bytes no longer match the digest stored at upload is not the proof
     * the customer sent (refused). A file stored before uploads were hashed gets its digest here.
     */
    private static function digest(OrderPaymentProof $proof): string
    {
        $sha256 = self::fileDigest($proof);

        if ($sha256 === null) {
            throw new RuntimeException(sprintf(
                'File bukti transfer #%d tidak ditemukan atau tidak terbaca sehingga tidak bisa dibandingkan dengan bukti pesanan lain. Tolak bukti ini dan minta pelanggan mengunggah ulang, atau cocokkan mutasinya lalu tandai lunas dari halaman pesanan.',
                $proof->id,
            ));
        }

        if ($proof->sha256 !== null && ! hash_equals($proof->sha256, $sha256)) {
            throw new RuntimeException(sprintf(
                'File bukti transfer #%d sudah berubah sejak diunggah. Tolak bukti ini dan minta pelanggan mengunggah ulang, atau cocokkan mutasinya lalu tandai lunas dari halaman pesanan.',
                $proof->id,
            ));
        }

        if ($proof->sha256 === null) {
            $proof->forceFill(['sha256' => $sha256])->save();
        }

        return $sha256;
    }

    /**
     * ON CONFLICT DO NOTHING waits for a concurrent claim of the same key to
     * commit or roll back, then skips or inserts.
     *
     * @return string|null another order that holds the claim: "#<number>", or "yang sudah dihapus"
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

        $holder = DB::table('payment_claims')->where('kind', $kind)->where('value', $value)->value('order_id');

        if ($holder !== null && (int) $holder === (int) $order->id) {
            return null;
        }

        $number = $holder === null ? null : Order::query()->whereKey($holder)->value('number');

        return $number === null ? 'yang sudah dihapus' : '#'.$number;
    }
}
