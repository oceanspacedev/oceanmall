<div id="autentikasi-dua-faktor" style="scroll-margin-top: 5rem">
    @if ($enrolling)
        {{-- The secret is saved, no code from it entered yet: only the code screen is open from here. --}}
        <div class="lg:grid lg:grid-cols-3 lg:gap-x-12 lg:gap-y-6">
            <x-shopper::section-heading
                class="lg:col-span-1"
                :title="__('shopper::pages/auth.account.two_factor_title')"
                description="Tinggal satu langkah: masukkan kode dari aplikasi autentikator."
            />
            <div class="mt-5 lg:col-span-2 lg:mt-0 lg:max-w-3xl">
                <x-shopper::card>
                    <div class="space-y-6 py-2">
                        <div>
                            <p class="text-sm font-medium text-gray-900 dark:text-white">
                                1. Pindai kode QR ini dengan aplikasi autentikator
                            </p>
                            <div class="mt-4">
                                {!! $this->user->getStoreAuthenticationQrCodeSvg() !!}
                            </div>
                        </div>

                        <div>
                            <p class="text-sm font-medium text-gray-900 dark:text-white">
                                2. Simpan kode pemulihan ini di tempat aman
                            </p>
                            <p class="mt-1 text-sm leading-5 text-gray-500 dark:text-gray-400">
                                Dipakai untuk masuk kalau ponsel hilang. Setiap kode berlaku satu kali.
                            </p>
                            <div class="mt-4 grid max-w-xl gap-1 rounded-lg bg-gray-50 p-4 text-sm dark:bg-gray-700">
                                @foreach ($this->user->getStoreAuthenticationRecoveryCodes() as $code)
                                    <span class="leading-5 text-gray-700 dark:text-gray-300">{{ $code }}</span>
                                @endforeach
                            </div>
                        </div>

                        <div>
                            <p class="text-sm font-medium text-gray-900 dark:text-white">
                                3. Masukkan kode 6 digit dari aplikasi
                            </p>
                            <div class="mt-4">
                                <x-filament::button tag="a" :href="route('cpanel.two-factor.show')" :spa-mode="false">
                                    Masukkan kode
                                </x-filament::button>
                            </div>
                        </div>
                    </div>
                </x-shopper::card>
            </div>
        </div>

        <x-filament-actions::modals />
    @else
        @include('shopper::livewire.components.account.two-factor')
    @endif
</div>
