<div class="space-y-4">
    <h3 class="text-lg leading-6 font-medium text-gray-900 dark:text-white">
        {{ __('shopper::pages/orders.private_notes') }}
    </h3>

    @if ($canWrite)
        <form wire:submit="addNote" class="space-y-3">
            <div>
                <label for="order_internal_note" class="sr-only">Catatan internal</label>
                <x-shopper::forms.textarea
                    id="order_internal_note"
                    wire:model="body"
                    rows="2"
                    :placeholder="__('shopper::forms.placeholder.leave_comment')"
                />
                @error('body')
                    <p class="mt-1 text-xs text-danger-600 dark:text-danger-400">{{ $message }}</p>
                @enderror
            </div>
            <div class="flex items-center justify-end">
                <x-filament::button type="submit" size="sm" wire:loading.attr="disabled">
                    <x-shopper::loader wire:loading wire:target="addNote" />
                    {{ __('shopper::forms.actions.send') }}
                </x-filament::button>
            </div>
        </form>
    @endif

    <div class="divide-y divide-gray-200 dark:divide-white/10">
        @forelse ($entries as $entry)
            <div class="{{ $loop->first ? '' : 'pt-3' }} {{ $loop->last ? '' : 'pb-3' }} text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2 text-gray-500 dark:text-gray-400">
                    <div class="flex items-center gap-1.5">
                        <span class="font-medium text-gray-800 dark:text-gray-200">
                            {{ $entry->author?->full_name ?: $entry->author?->email ?: 'Sistem' }}
                        </span>
                        @if ($entry->type === \App\Models\OrderNote::TYPE_AUDIT)
                            <x-filament::badge size="sm" color="warning">Audit</x-filament::badge>
                        @endif
                    </div>
                    <span>{{ $entry->created_at?->translatedFormat('d M Y H:i') }}</span>
                </div>
                <p class="mt-1.5 om-pre-line text-gray-700 dark:text-gray-200">{{ $entry->body }}</p>
            </div>
        @empty
            @if ($order->notes)
                <p class="text-sm om-pre-line text-gray-500 dark:text-gray-400">
                    {{ $order->notes }}
                </p>
            @else
                <p class="text-xs text-gray-500 dark:text-gray-400">Belum ada catatan internal.</p>
            @endif
        @endforelse
    </div>
</div>
