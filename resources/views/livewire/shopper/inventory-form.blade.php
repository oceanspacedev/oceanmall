{{-- Shopper's settings/locations/_form, minus wire:click="store" on the button: the form's own
     wire:submit saves once, and only a form the browser accepts. --}}
<form wire:submit="store" class="mt-10">
    {{ $this->form }}

    <div class="mt-10 border-t border-gray-200 pt-10 dark:border-white/10">
        <div class="flex items-center justify-end">
            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="store">
                <x-shopper::loader wire:loading wire:target="store" class="text-white" />
                {{ __('shopper::forms.actions.save') }}
            </x-filament::button>
        </div>
    </div>
</form>
