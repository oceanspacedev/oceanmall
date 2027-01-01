<x-shopper::container class="py-5">
    <x-shopper::breadcrumb :back="route('shopper.products.index')">
        <x-untitledui-chevron-left class="size-4 shrink-0 text-gray-300 dark:text-gray-600" />
        <x-shopper::breadcrumb.link
            :link="route('shopper.products.index')"
            :title="__('shopper::pages/products.menu')"
        />
    </x-shopper::breadcrumb>

    <x-shopper::heading class="mt-5" title="Bundle">
        <x-slot name="action">
            <div class="flex flex-wrap items-center gap-3">
                @foreach ([$this->exportAction, $this->importAction, $this->createAction] as $action)
                    @if ($action->isVisible())
                        {{ $action }}
                    @endif
                @endforeach
            </div>
        </x-slot>
    </x-shopper::heading>

    <p class="mt-2 max-w-3xl text-sm text-gray-500 dark:text-gray-400">
        Bundle adalah SKU yang terdiri dari SKU lain. Stoknya mengikuti stok isinya, dan pesanannya mengambil stok isinya dari satu gudang.
    </p>

    @if ($preview = $this->importPreview)
        <section
            class="mt-8 rounded-xl bg-white p-5 ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10"
            aria-labelledby="bundle-import-heading"
        >
            @if ($preview->failed())
                <h3 id="bundle-import-heading" class="text-base font-semibold text-gray-950 dark:text-white">
                    Berkas belum bisa diimpor
                </h3>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                    {{ count($preview->errors) }} kesalahan. Tidak ada yang disimpan. Perbaiki berkasnya, lalu impor lagi.
                </p>
                <ul
                    class="mt-4 max-h-96 divide-y divide-gray-100 overflow-y-auto rounded-lg ring-1 ring-gray-950/10 dark:divide-white/10 dark:ring-white/10"
                >
                    @foreach ($preview->errors as $error)
                        <li class="flex gap-3 px-3 py-2 text-sm">
                            @if ($error['rows'] !== [])
                                <span class="shrink-0 font-medium text-danger-600 tabular-nums dark:text-danger-400">
                                    {{ \App\Actions\Product\BundleImport::rows($error['rows']) }}
                                </span>
                            @endif

                            <span class="text-gray-700 dark:text-gray-200">{{ $error['message'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @else
                <h3 id="bundle-import-heading" class="text-base font-semibold text-gray-950 dark:text-white">
                    {{ \App\Livewire\Shopper\Pages\BundleIndex::changes($preview) ? 'Periksa sebelum mengimpor' : 'Tidak ada yang berubah' }}
                </h3>
                <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach ([
                        'Bundle baru' => $preview->new,
                        'Isinya diubah' => $preview->changed,
                        'Tidak berubah' => $preview->unchanged,
                        'Stok sendiri dikosongkan' => number_format($preview->clearedUnits(), 0, ',', '.') . ' unit',
                    ] as $label => $value)
                        <div class="rounded-lg px-3 py-2 ring-1 ring-gray-950/10 dark:ring-white/10">
                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                            <dd class="mt-1 text-base font-semibold text-gray-950 tabular-nums dark:text-white">
                                {{ $value }}
                            </dd>
                        </div>
                    @endforeach
                </dl>

                @if ($preview->changes !== [])
                    <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                        Isi bundle ini diganti dengan isi dari berkas. Jumlahnya per paket.
                    </p>
                    <div
                        class="mt-2 max-h-96 overflow-y-auto rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10"
                    >
                        <table class="min-w-full divide-y divide-gray-100 text-sm dark:divide-white/10">
                            <thead class="bg-gray-50 dark:bg-white/5">
                                <tr>
                                    <th class="px-3 py-2 text-left font-medium text-gray-600 dark:text-gray-300">SKU</th>
                                    <th class="px-3 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Nama</th>
                                    <th class="px-3 py-2 text-left font-medium text-gray-600 dark:text-gray-300">
                                        Isi sekarang
                                    </th>
                                    <th class="px-3 py-2 text-left font-medium text-gray-600 dark:text-gray-300">
                                        Isi dari berkas
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($preview->changes as $change)
                                    <tr class="align-top">
                                        <td class="px-3 py-2 text-gray-950 dark:text-white">{{ $change['sku'] ?? '-' }}</td>
                                        <td class="px-3 py-2 text-gray-700 dark:text-gray-200">{{ $change['name'] }}</td>
                                        @foreach ([$change['before'], $change['after']] as $contents)
                                            <td class="px-3 py-2 text-gray-700 dark:text-gray-200">
                                                <ul>
                                                    @foreach ($contents as $line)
                                                        <li>{{ $line }}</li>
                                                    @endforeach
                                                </ul>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($preview->changed > count($preview->changes))
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                            {{ number_format($preview->changed - count($preview->changes), 0, ',', '.') }} bundle lain juga diganti isinya. Bagi berkasnya untuk melihat semuanya.
                        </p>
                    @endif
                @endif

                @if ($preview->cleared !== [])
                    <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                        SKU ini jadi bundle. Stok sendirinya dikosongkan, lalu stoknya mengikuti isinya:
                    </p>
                    <div
                        class="mt-2 max-h-64 overflow-y-auto rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10"
                    >
                        <table class="min-w-full divide-y divide-gray-100 text-sm dark:divide-white/10">
                            <thead class="bg-gray-50 dark:bg-white/5">
                                <tr>
                                    <th class="px-3 py-2 text-left font-medium text-gray-600 dark:text-gray-300">SKU</th>
                                    <th class="px-3 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Nama</th>
                                    <th class="px-3 py-2 text-right font-medium text-gray-600 dark:text-gray-300">
                                        Stok sendiri
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($preview->cleared as $sku)
                                    <tr>
                                        <td class="px-3 py-2 text-gray-950 dark:text-white">{{ $sku['sku'] ?? '-' }}</td>
                                        <td class="px-3 py-2 text-gray-700 dark:text-gray-200">{{ $sku['name'] }}</td>
                                        <td class="px-3 py-2 text-right text-gray-950 tabular-nums dark:text-white">
                                            {{ number_format($sku['units'], 0, ',', '.') }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif

            <div class="mt-5 flex flex-wrap items-center gap-3">
                @if ($this->confirmImportAction->isVisible())
                    {{ $this->confirmImportAction }}
                @endif

                {{ $this->dropImportAction }}
            </div>
        </section>
    @endif

    <div class="mt-8">
        {{ $this->table }}
    </div>

    <x-filament-actions::modals />
</x-shopper::container>
