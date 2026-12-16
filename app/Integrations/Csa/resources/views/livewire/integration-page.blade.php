<x-shopper::container class="space-y-6 py-5">
    <x-shopper::breadcrumb :back="route('shopper.dashboard')">
        <x-untitledui-chevron-left class="size-4 shrink-0 text-gray-300 dark:text-gray-600" />
        <x-shopper::breadcrumb.link
            :link="route('shopper.dashboard')"
            :title="__('shopper::pages/dashboard.menu')"
        />
    </x-shopper::breadcrumb>

    <x-shopper::heading title="Integrasi CSA">
        <x-slot:action>
            <div class="flex flex-wrap items-center gap-2">
                @if ($activeEnabled)
                    <x-filament::badge color="success">Aktif</x-filament::badge>
                @elseif ($configured)
                    <x-filament::badge color="warning">Terhubung · Nonaktif</x-filament::badge>
                @else
                    <x-filament::badge color="gray">Belum Dikonfigurasi (.env)</x-filament::badge>
                @endif

                @if ($activeEnabled && $canManageSync)
                    <x-filament::button
                        type="button"
                        wire:click="syncPendingNow"
                        wire:loading.attr="disabled"
                        color="primary"
                        size="sm"
                        icon="heroicon-o-arrow-path"
                    >
                        <span wire:loading.remove wire:target="syncPendingNow">Sinkronkan Tertunda</span>
                        <span wire:loading wire:target="syncPendingNow">Memproses…</span>
                    </x-filament::button>
                @endif
            </div>
        </x-slot:action>
    </x-shopper::heading>

    <x-shopper::tabs-navigation
        wire:model.live="activeTab"
        :tabs="$tabs"
        :active="$activeTab"
    />

    @if (! empty($warnings))
        <div class="space-y-2">
            @foreach ($warnings as $warning)
                <x-shopper::alert color="warning" icon="heroicon-o-exclamation-triangle" :message="$warning" />
            @endforeach
        </div>
    @endif

    @if ($activeTab === 'queue')
        <div class="om-stat-grid-4">
            <x-shopper::card>
                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">Tersinkron</p>
                <p class="mt-1 font-heading text-xl font-bold text-success-600 dark:text-success-400 om-tabular">
                    {{ number_format($counts['synced'], 0, ',', '.') }}
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Tercatat di sistem CSA</p>
            </x-shopper::card>

            <x-shopper::card>
                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">Gagal / Perlu Cek</p>
                <p class="mt-1 font-heading text-xl font-bold text-danger-600 dark:text-danger-400 om-tabular">
                    {{ number_format($counts['failed'], 0, ',', '.') }}
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Posting atau batal ditolak</p>
            </x-shopper::card>

            <x-shopper::card>
                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">Dalam Antrean</p>
                <p class="mt-1 font-heading text-xl font-bold text-primary-600 dark:text-primary-400 om-tabular">
                    {{ number_format($counts['pending'], 0, ',', '.') }}
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Menunggu proses queue</p>
            </x-shopper::card>

            <x-shopper::card>
                <p class="text-xs font-medium text-gray-500 dark:text-gray-400">Dibatalkan di CSA</p>
                <p class="mt-1 font-heading text-xl font-bold text-gray-900 dark:text-white om-tabular">
                    {{ number_format($counts['cancelled'], 0, ',', '.') }}
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Dokumen terhapus via cancel</p>
            </x-shopper::card>
        </div>

        <div>
            {{ $this->table }}
        </div>
    @else
        <form wire:submit="saveSettings" class="space-y-8">
            {{ $this->form }}

            @if ($canManageSettings)
                <div class="flex justify-end border-t border-gray-200 pt-5 dark:border-white/10">
                    <x-filament::button
                        type="submit"
                        color="primary"
                        icon="heroicon-o-check"
                        wire:loading.attr="disabled"
                    >
                        <span wire:loading.remove wire:target="saveSettings">Simpan Konfigurasi CSA</span>
                        <span wire:loading wire:target="saveSettings">Menyimpan…</span>
                    </x-filament::button>
                </div>
            @endif
        </form>
    @endif

    <x-filament-actions::modals />
</x-shopper::container>
