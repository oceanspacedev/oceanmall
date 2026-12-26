<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderNotificationType: string
{
    case AwaitingPayment = 'awaiting_payment';
    case OrderPlaced = 'order_placed';
    case Paid = 'paid';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case ProofRejected = 'proof_rejected';
    case ReturnApproved = 'return_approved';
    case ReturnRejected = 'return_rejected';
    case ReturnReceived = 'return_received';
    case Refunded = 'refunded';
    case PaymentUnderReview = 'payment_under_review';

    /** Whether it tells the buyer where a parcel is, which nobody reads of a cancelled order. */
    public function isAboutParcel(): bool
    {
        return $this === self::Shipped || $this === self::Delivered;
    }

    /**
     * @param  array{awaiting_pickup?: bool}  $context
     */
    public function title(array $context = []): string
    {
        return match ($this) {
            self::AwaitingPayment => 'Menunggu pembayaran',
            self::OrderPlaced => 'Pesanan dibuat',
            self::Paid => 'Pembayaran diterima',
            self::Shipped => ($context['awaiting_pickup'] ?? false) ? 'Resi pesanan sudah terbit' : 'Pesanan dikirim',
            self::Delivered => 'Pesanan sampai',
            self::Cancelled => 'Pesanan dibatalkan',
            self::ProofRejected => 'Bukti transfer ditolak',
            self::ReturnApproved => 'Retur disetujui',
            self::ReturnRejected => 'Retur ditolak',
            self::ReturnReceived => 'Barang retur diterima',
            self::Refunded => 'Pengembalian dana dicatat',
            self::PaymentUnderReview => 'Pembayaran sedang ditinjau',
        };
    }

    /**
     * @param  array{reason?: string, notes?: string, return_id?: int, amount?: string, method?: string, awaiting_pickup?: bool, arrived?: bool, do_not_pay_until?: string}  $context
     */
    public function body(string $orderNumber, array $context = []): string
    {
        $reason = self::sentence('Alasan', $context['reason'] ?? '');
        $notes = self::sentence('Catatan dari kami', $context['notes'] ?? '');
        $return = isset($context['return_id']) ? "retur #{$context['return_id']}" : 'retur';
        $amount = isset($context['amount']) ? " {$context['amount']}" : '';
        $via = isset($context['method']) ? " via {$context['method']}" : '';

        return match ($this) {
            self::AwaitingPayment => "Pesanan {$orderNumber} menunggu pembayaran. Selesaikan sebelum batas waktunya.",
            self::OrderPlaced => "Pesanan {$orderNumber} berhasil dibuat dan segera kami proses.",
            self::Paid => "Pembayaran untuk pesanan {$orderNumber} sudah kami terima.",
            self::Shipped => ($context['awaiting_pickup'] ?? false)
                ? "Pesanan {$orderNumber} sudah dikemas dan menunggu dijemput kurir."
                : "Pesanan {$orderNumber} sedang dalam pengiriman.",
            self::Delivered => "Pesanan {$orderNumber} sudah sampai."
                .(($context['arrived'] ?? false) ? ' Terima kasih sudah berbelanja.' : ' Silakan konfirmasi jika sudah diterima.'),
            self::Cancelled => "Pesanan {$orderNumber} telah dibatalkan."
                .($amount === '' ? '' : " Dana{$amount} akan kami kembalikan.")
                .(isset($context['do_not_pay_until']) ? " Jangan membayar VA atau QR lamanya: masih bisa menerima uang sampai {$context['do_not_pay_until']}." : ''),
            self::ProofRejected => "Bukti transfer untuk pesanan {$orderNumber} ditolak.{$reason}"
                .' Unggah ulang bukti transfer yang benar di halaman pesanan.'
                .' Jika kamu sudah mentransfer sesuai tagihan, hubungi kami.',
            self::ReturnApproved => "Permintaan {$return} untuk pesanan {$orderNumber} disetujui.{$notes} Lihat detailnya di halaman pesanan.",
            self::ReturnRejected => "Permintaan {$return} untuk pesanan {$orderNumber} ditolak.{$reason} Hubungi kami jika ada pertanyaan.",
            self::ReturnReceived => "Barang {$return} untuk pesanan {$orderNumber} sudah kami terima."
                .' Jika retur ini disertai pengembalian dana, kami kabari lagi saat pengembaliannya kami catat.',
            self::Refunded => "Pengembalian dana{$amount} untuk pesanan {$orderNumber} sudah kami catat{$via}."
                .' Hubungi kami jika dananya belum kamu terima.',
            self::PaymentUnderReview => "Kami menerima pembayaran{$amount} untuk pesanan {$orderNumber} yang ".($context['notes'] ?? 'tidak dapat kami proses').'.'
                .' Tim kami sedang meninjaunya dan akan menghubungimu soal pengembalian dananya. Mohon jangan membayar lagi.',
        };
    }

    /** " Label: text." with the text's own closing punctuation kept, or "" for no text. */
    private static function sentence(string $label, string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            return '';
        }

        return " {$label}: ".(preg_match('/[.!?]$/u', $text) === 1 ? $text : $text.'.');
    }
}
