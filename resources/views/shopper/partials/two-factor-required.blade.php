{{--
    Top of /cpanel/profile while EnsureStaffHasTwoFactor sends every other page here. Enabling or disabling the
    factor updates only its own component further down, which tells this notice (App\Livewire\Shopper\Account\TwoFactor).
--}}
<div
    x-data="{ open: @js($open) }"
    x-show="open"
    x-on:two-factor-required.window="open = $event.detail.required"
    @style(['display: none' => ! $open])
    class="rounded-md bg-warning-50 p-4 ring-1 ring-warning-200 dark:bg-warning-800/20 dark:ring-warning-800"
    role="status"
>
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="text-sm leading-5 font-medium text-gray-900 dark:text-white">
                Menu lain terbuka setelah Autentikasi Dua Faktor aktif
            </p>
            <p class="mt-1 text-sm leading-5 text-gray-500 dark:text-gray-400">
                Pasang aplikasi autentikator di ponsel, misalnya Google Authenticator, lalu aktifkan di halaman ini.
            </p>
        </div>

        <x-filament::button
            x-on:click="document.getElementById('autentikasi-dua-faktor')?.scrollIntoView({ behavior: 'smooth' })"
        >
            Aktifkan sekarang
        </x-filament::button>
    </div>
</div>
