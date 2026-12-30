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
                @if ($this->createAction->isVisible())
                    {{ $this->createAction }}
                @endif
            </div>
        </x-slot>
    </x-shopper::heading>

    <p class="mt-2 max-w-3xl text-sm text-gray-500 dark:text-gray-400">
        Bundle adalah SKU yang terdiri dari SKU lain. Stoknya mengikuti stok isinya, dan pesanannya mengambil stok isinya dari satu gudang.
    </p>

    <div class="mt-8">
        {{ $this->table }}
    </div>

    <x-filament-actions::modals />
</x-shopper::container>
