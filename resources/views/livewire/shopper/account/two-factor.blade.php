<div>
    @if ($pendingEnrolment)
        <div class="mb-6">
            <x-shopper::card>
                <x-slot name="title">
                    <h3 class="text-base leading-6 font-medium text-gray-900 dark:text-white">Menunggu verifikasi</h3>
                </x-slot>

                <div class="space-y-4 py-2">
                    @if (! $canManageConfirmed)
                        <p>{{ __($this->enabled ? 'shopper::pages/auth.account.two_factor_enabled' : 'shopper::pages/auth.account.two_factor_disabled') }}</p>
                    @endif
                    @if (filled($pendingQrCode))
                        <p class="text-sm leading-5 text-gray-500 dark:text-gray-400">
                            Pindai kode QR ini, lalu konfirmasi dengan kode 6 digit dari autentikator baru.
                            Autentikator yang sudah aktif tetap dipakai sampai kode baru itu berhasil.
                        </p>
                        <div>{!! $pendingQrCode !!}</div>
                        <a href="{{ route('cpanel.two-factor.show') }}">Konfirmasi kode</a>
                    @else
                        <p class="text-sm leading-5 text-gray-500 dark:text-gray-400">
                            Ada pengaturan autentikator yang belum selesai. Sesi ini tidak menampilkan kode rahasianya.
                            Mulai pengaturan baru jika Anda ingin mengganti autentikator.
                        </p>
                    @endif
                </div>

                @if (filled($pendingQrCode))
                <div class="flex justify-end py-2">
                    <x-filament::button
                        wire:click="startConfirmingPassword('cancelPendingStoreEnrolment')"
                        type="button"
                        color="gray"
                        wire:loading.attr="disabled"
                    >
                        Batalkan pengaturan
                    </x-filament::button>
                </div>
                @endif
            </x-shopper::card>
        </div>
    @endif

    @if ($canManageConfirmed && $this->enabled)
        <x-shopper::card>
            <x-slot name="title">Ganti autentikator</x-slot>
            <x-filament::button wire:click="startConfirmingPassword('enableTwoFactorAuthentication')" type="button">
                Ganti autentikator
            </x-filament::button>
        </x-shopper::card>
    @endif
    @if (! $pendingEnrolment || $canManageConfirmed)
        @include('shopper::livewire.components.account.two-factor')
    @else
        <x-filament-actions::modals />
    @endif
</div>
