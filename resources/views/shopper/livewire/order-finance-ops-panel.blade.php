<div class="space-y-5">
    @if ($disputes->isNotEmpty())
        <x-shopper::card>
            <x-slot:title>
                <div class="flex items-center justify-between gap-2">
                    <x-shopper::section-heading
                        title="Antrean Sengketa Pembayaran"
                        description="Perlu peninjauan tim Finance / CS."
                    />
                    <x-filament::badge color="danger">
                        {{ $disputes->where('status', 'open')->count() }} terbuka
                    </x-filament::badge>
                </div>
            </x-slot:title>

            <div class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($disputes as $dispute)
                    <div class="flex flex-wrap items-center justify-between gap-3 {{ $loop->first ? '' : 'pt-3' }} {{ $loop->last ? '' : 'pb-3' }} text-xs">
                        <div class="space-y-1">
                            <p class="font-semibold text-gray-900 dark:text-white">
                                {{ $dispute->typeLabel() }} · {{ \App\Support\ProviderNames::payment($dispute->driver) }}
                                <span class="om-mono break-all text-gray-500">({{ $dispute->reference }})</span>
                            </p>
                            <div class="flex flex-wrap items-center gap-2 text-gray-600 dark:text-gray-300">
                                @if ($dispute->verifiedAmount() === null)
                                    <strong>Nominal tidak diketahui</strong>
                                    @if ($dispute->expected_amount !== null)
                                        <span>· Nilai pesanan {{ shopper_money_format((int) $dispute->expected_amount, (string) $order->currency_code) }}</span>
                                    @endif
                                @else
                                    <span>Nominal: <strong>{{ shopper_money_format($dispute->verifiedAmount(), (string) $dispute->currency_code) }}</strong></span>
                                @endif
                                <x-filament::badge size="sm" :color="$dispute->status === 'open' ? 'danger' : 'gray'">
                                    {{ $dispute->statusLabel() }}
                                </x-filament::badge>
                                @if ($dispute->reason)
                                    <span>· {{ $dispute->reason }}</span>
                                @endif
                            </div>
                        </div>

                        @if ($dispute->status === 'open')
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($dispute->refundAmount() === null)
                                    <div class="max-w-xs">
                                        <x-filament::input.wrapper :prefix="$order->currency_code" :valid="! $errors->has('disputeRefundAmounts.'.$dispute->id)">
                                            <x-filament::input
                                                type="text"
                                                inputmode="numeric"
                                                wire:model="disputeRefundAmounts.{{ $dispute->id }}"
                                                placeholder="Nominal refund"
                                                aria-label="Nominal refund sengketa"
                                            />
                                        </x-filament::input.wrapper>
                                    </div>
                                @endif
                                <x-filament::button wire:click="resolveDisputeRefund({{ $dispute->id }})" wire:confirm="Catat bahwa dana sengketa ini sudah dikembalikan ke pembeli? Catatan ini tidak bisa dibatalkan." size="xs" color="danger">
                                    Catat Refund Sengketa
                                </x-filament::button>
                                <x-filament::button wire:click="dismissDispute({{ $dispute->id }})" wire:confirm="Tutup sengketa ini tanpa mencatat refund?" size="xs" color="gray">
                                    Tutup
                                </x-filament::button>
                            </div>
                            @error('disputeRefundAmounts.'.$dispute->id)
                                <p class="w-full text-right text-danger-600 dark:text-danger-400">{{ $message }}</p>
                            @enderror
                        @endif
                    </div>
                @endforeach
            </div>
        </x-shopper::card>
    @endif

    @if ($proofs->isNotEmpty())
        <x-shopper::card
            title="Bukti Transfer Bank Manual"
            description="Verifikasi lampiran mutasi transfer pelanggan."
        >
            <div class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($proofs as $proof)
                    <div class="{{ $loop->first ? '' : 'pt-3' }} {{ $loop->last ? '' : 'pb-3' }} text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold text-gray-900 dark:text-white">
                                        #{{ $proof->id }} · {{ $proof->sender_bank ?: 'Bank' }} — {{ $proof->sender_name ?: 'Pelanggan' }}
                                    </span>
                                    @if ($proof->transfer_amount)
                                        <span class="font-medium text-gray-700 dark:text-gray-200 om-tabular">
                                            ({{ shopper_money_format((int) $proof->transfer_amount, (string) $order->currency_code) }})
                                        </span>
                                    @endif
                                    <x-filament::badge
                                        size="sm"
                                        :color="match ($proof->status) { 'approved' => 'success', 'rejected' => 'danger', default => 'warning' }"
                                    >
                                        {{ $proof->statusLabel() }}
                                    </x-filament::badge>
                                </div>
                                <p class="text-gray-500 dark:text-gray-400">
                                    Diunggah {{ $proof->created_at?->translatedFormat('d M Y H:i') }}
                                </p>
                            </div>

                            <x-filament::button
                                tag="a"
                                :href="route('shopper.orders.payment-proofs.show', ['order' => $order->id, 'proof' => $proof->id])"
                                target="_blank"
                                size="xs"
                                color="gray"
                                icon="heroicon-o-eye"
                            >
                                Lihat Bukti ({{ $proof->original_name }})
                            </x-filament::button>
                        </div>

                        @if ($proof->status === 'pending')
                            <div class="mt-3 grid grid-cols-1 gap-2 border-t border-gray-100 pt-3 sm:grid-cols-2 dark:border-white/10">
                                <div class="flex items-center gap-2">
                                    <div class="min-w-0 flex-1">
                                        <x-filament::input.wrapper>
                                            <x-filament::input type="text" wire:model="proofBankRef" placeholder="Ref mutasi bank (wajib)" />
                                        </x-filament::input.wrapper>
                                    </div>
                                    <x-filament::button wire:click="approveProof({{ $proof->id }})" size="xs" color="primary">
                                        Setujui &amp; Lunas
                                    </x-filament::button>
                                </div>

                                <div class="flex items-center gap-2">
                                    <div class="min-w-0 flex-1">
                                        <x-filament::input.wrapper>
                                            <x-filament::input type="text" wire:model="proofRejectReason" placeholder="Alasan penolakan" />
                                        </x-filament::input.wrapper>
                                    </div>
                                    <x-filament::button wire:click="rejectProof({{ $proof->id }})" size="xs" color="danger">
                                        Tolak
                                    </x-filament::button>
                                </div>
                            </div>
                        @elseif ($proof->verification_notes)
                            <p class="mt-2 text-gray-600 dark:text-gray-300">Catatan verifikasi: {{ $proof->verification_notes }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-shopper::card>
    @endif

    @if ($returns->isNotEmpty())
        <x-shopper::card
            title="Permintaan Retur (RMA)"
            description="Persetujuan pengembalian barang dan restock gudang."
        >
            <div class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($returns as $ret)
                    <div class="space-y-2 {{ $loop->first ? '' : 'pt-3' }} {{ $loop->last ? '' : 'pb-3' }} text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold text-gray-900 dark:text-white">RMA #{{ $ret->id }} · {{ $ret->reason }}</span>
                                    <x-filament::badge
                                        size="sm"
                                        :color="match ($ret->status) { 'approved' => 'info', 'restocked', 'refunded' => 'success', 'rejected' => 'danger', default => 'warning' }"
                                    >
                                        {{ $ret->statusLabel() }}
                                    </x-filament::badge>
                                </div>
                                @if ($ret->description)
                                    <p class="text-gray-600 dark:text-gray-300">{{ $ret->description }}</p>
                                @endif
                            </div>

                            <div class="flex items-center gap-2">
                                @if ($ret->status === 'requested')
                                    <x-filament::button wire:click="approveReturn({{ $ret->id }})" size="xs" color="primary">
                                        Setujui
                                    </x-filament::button>
                                    <x-filament::input.wrapper>
                                        <x-filament::input type="text" wire:model="returnRejectReasons.{{ $ret->id }}" maxlength="500" placeholder="Alasan penolakan" />
                                    </x-filament::input.wrapper>
                                    <x-filament::button wire:click="rejectReturn({{ $ret->id }})" size="xs" color="danger">
                                        Tolak
                                    </x-filament::button>
                                @elseif ($ret->status === 'approved' && ! $ret->restocked_at)
                                    <x-filament::button wire:click="restockReturn({{ $ret->id }})" size="xs" color="primary">
                                        Barang Diterima &amp; Restock
                                    </x-filament::button>
                                @endif
                            </div>
                        </div>

                        <ul class="list-disc pl-4 text-gray-600 dark:text-gray-400">
                            @foreach ((array) $ret->items as $item)
                                <li>{{ $item['name'] ?? 'Item' }} × {{ $item['qty'] ?? 1 }}</li>
                            @endforeach
                        </ul>

                        @if (filled($ret->evidence_paths) && (auth()->user()?->isAdmin() || \Illuminate\Support\Facades\Gate::any(['read_orders', 'edit_orders'])))
                            <ul class="flex flex-wrap gap-2">
                                @foreach (array_keys($ret->evidence_paths) as $index)
                                    <li>
                                        <a
                                            href="{{ route('shopper.orders.returns.evidence', ['order' => $order->id, 'returnRequest' => $ret->id, 'index' => $index]) }}"
                                            target="_blank"
                                            rel="noopener"
                                            class="text-primary-600 underline dark:text-primary-400"
                                        >
                                            Bukti retur {{ $index + 1 }}
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-shopper::card>
    @endif

    @php
        $refundFormOpen = $errors->hasAny(['refundAmount', 'refundMethod', 'refundReference', 'refundReason']);
    @endphp
    <div x-data="{ open: {{ $refundFormOpen ? 'true' : 'false' }} }">
        <x-shopper::card>
            <x-slot:title>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::section.heading class="font-heading font-semibold text-gray-950 dark:text-white">
                            Buku Besar Refund
                        </x-filament::section.heading>
                        <x-filament::badge size="sm" :color="$refundedTotal > 0 ? 'warning' : 'gray'">
                            Sudah dikembalikan: {{ shopper_money_format($refundedTotal, (string) $order->currency_code) }}
                        </x-filament::badge>
                    </div>
                    @if ($refundedTotal < (int) $order->price_amount && in_array($order->payment_status?->value, ['paid', 'partially_refunded'], true))
                        <x-filament::button
                            type="button"
                            size="xs"
                            color="gray"
                            x-on:click="open = ! open"
                        >
                            <span x-show="! open">Catat Refund</span>
                            <span x-show="open" x-cloak>Tutup Form</span>
                        </x-filament::button>
                    @endif
                </div>
            </x-slot:title>

            <div class="space-y-4">
                @if ($refunds->isNotEmpty())
                    <div class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($refunds as $refund)
                            @php
                                $refundStatus = $refund->status instanceof \BackedEnum ? $refund->status->value : (string) $refund->status;
                            @endphp
                            <div class="flex flex-wrap items-center justify-between gap-2 {{ $loop->first ? '' : 'pt-3' }} {{ $loop->last ? '' : 'pb-3' }} text-xs">
                                <div>
                                    <p class="font-semibold text-gray-900 dark:text-white om-tabular">
                                        {{ shopper_money_format((int) $refund->amount, (string) $refund->currency) }}
                                        <span class="font-normal text-gray-500">· {{ in_array($refund->method, [null, '', 'manual_bank_transfer'], true) ? 'Transfer Bank Manual' : ($refund->method === 'gateway' ? 'Lewat penyedia pembayaran' : $refund->method) }} (<span class="break-all">{{ $refund->reference ?: '-' }}</span>)</span>
                                    </p>
                                    <p class="mt-0.5 text-gray-600 dark:text-gray-300">{{ $refund->reason }}</p>
                                </div>
                                <x-filament::badge size="sm" :color="$refundStatus === 'refunded' ? 'success' : 'gray'">
                                    {{ $refund->status instanceof \Shopper\Core\Contracts\HasLabel ? $refund->status->getLabel() : $refundStatus }}
                                </x-filament::badge>
                            </div>
                        @endforeach
                    </div>
                @elseif ($refundedTotal < (int) $order->price_amount && in_array($order->payment_status?->value, ['paid', 'partially_refunded'], true))
                    <p x-show="! open" class="text-sm text-gray-500 dark:text-gray-400">
                        Belum ada catatan refund untuk pesanan ini.
                    </p>
                @else
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        Belum ada catatan refund untuk pesanan ini.
                    </p>
                @endif

                @if ($refundedTotal < (int) $order->price_amount && in_array($order->payment_status?->value, ['paid', 'partially_refunded'], true))
                    <form
                        wire:submit="recordRefund"
                        x-show="open"
                        x-cloak
                        class="space-y-4 {{ $refunds->isNotEmpty() ? 'border-t border-gray-200 pt-4 dark:border-white/10' : '' }}"
                    >
                        {{ $this->refundForm }}

                        <div class="flex justify-end">
                            <x-filament::button type="submit" size="sm" color="primary" icon="phosphor-arrow-u-up-left">
                                Catat Refund
                            </x-filament::button>
                        </div>
                    </form>
                @endif
            </div>
        </x-shopper::card>
    </div>
</div>
