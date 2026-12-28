<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Mckenziearts\Icons\Untitledui\Enums\Untitledui;
use Shopper\Components\OnboardingWizard;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Setting;
use Shopper\Models\Contracts\ShopperUser;
use Shopper\Traits\SaveSettings;

/**
 * The store setup at /cpanel/initialize. Shopper's (a final class) wrote the store's name, code and address
 * over the default warehouse, whose stock and courier origin are its own, and saved every step by itself:
 * leaving at the third step counted as a finished setup. Here nothing is stored before the last button, and
 * a warehouse is made only for a store that has none.
 *
 * @property-read Schema $form
 */
class InitializationWizard extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use SaveSettings;

    private const array KEYS = [
        'name',
        'email',
        'country_id',
        'currencies',
        'default_currency_id',
        'street_address',
        'postal_code',
        'state',
        'city',
        'phone_number',
        'facebook_link',
        'instagram_link',
        'twitter_link',
    ];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, array<int, string>> */
    #[Locked]
    public array $countryOptions = [];

    /** @var array<int, string> */
    #[Locked]
    public array $currencyOptions = [];

    public function mount(): void
    {
        $this->authorizeSetup();

        $this->countryOptions = Country::query()
            ->orderBy('name')
            ->get(['id', 'name', 'region'])
            ->sortBy('region')
            ->groupBy('region')
            ->map(static fn ($countries): array => $countries->pluck('name', 'id')->all())
            ->all();
        $this->currencyOptions = Currency::query()->orderBy('name')->pluck('name', 'id')->all();

        $stored = Setting::query()
            ->whereIn('key', self::KEYS)
            ->get(['key', 'value'])
            ->mapWithKeys(static fn (Setting $setting): array => [$setting->key => $setting->value])
            ->filter(static fn (mixed $value): bool => filled($value))
            ->all();

        $this->form->fill([...$this->homeMarket(), ...$stored]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                OnboardingWizard::make([$this->storeStep(), $this->addressStep(), $this->socialStep()])
                    ->contained(false)
                    ->nextAction(static fn (Action $action): Action => $action->label(__('shopper::forms.actions.next'))->icon(null))
                    ->previousAction(static fn (Action $action): Action => $action->label(__('shopper::forms.actions.back')))
                    ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                        <x-filament::button type="submit" wire:loading.attr="disabled">
                            <x-shopper::loader wire:loading wire:target="save" class="text-white" />
                            {{ __('shopper::pages/onboarding.action') }}
                        </x-filament::button>
                    BLADE))),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->authorizeSetup();

        $state = array_intersect_key($this->form->getState(), array_flip(self::KEYS));

        DB::transaction(function () use ($state): void {
            $this->saveSettings($state);
            $this->makeFirstWarehouse($state);
        });

        Notification::make()
            ->title(__('shopper::notifications.initialize'))
            ->success()
            ->send();

        $this->redirectRoute('shopper.dashboard', navigate: true);
    }

    public function render(): ViewContract
    {
        return view('shopper::livewire.components.initialization.wizard');
    }

    private function storeStep(): Step
    {
        return Step::make(__('shopper::pages/onboarding.step_one_title'))
            ->schema([
                $this->stepHeader('untitledui-heading-02', 'step_1', 'tell_about', 'step_1_description'),
                Grid::make()
                    ->schema([
                        TextInput::make('name')
                            ->label(__('shopper::forms.label.store_name'))
                            ->prefixIcon(Untitledui::Shop)
                            ->inlinePrefix()
                            ->maxLength(100)
                            ->required(),
                        TextInput::make('email')
                            ->label(__('shopper::forms.label.email'))
                            ->prefixIcon(Untitledui::Mail)
                            ->inlinePrefix()
                            ->autocomplete('email')
                            ->placeholder('toko@contoh.com')
                            ->email()
                            ->required(),
                    ]),
                Select::make('country_id')
                    ->label(__('shopper::forms.label.country'))
                    ->options($this->countryOptions)
                    ->searchable()
                    ->native(false),
                Select::make('currencies')
                    ->label(__('shopper::forms.label.currencies'))
                    ->helperText(__('shopper::pages/onboarding.currencies_description'))
                    ->options($this->currencyOptions)
                    ->searchable()
                    ->multiple()
                    ->minItems(1)
                    ->required()
                    ->live()
                    ->afterStateUpdated(static function (Get $get, Set $set, ?array $state): void {
                        if (! in_array($get('default_currency_id'), $state ?? [], false)) {
                            $set('default_currency_id', count($state ?? []) === 1 ? array_first($state) : null);
                        }
                    })
                    ->native(false),
                Select::make('default_currency_id')
                    ->label(__('shopper::forms.label.default_currency'))
                    ->helperText(__('shopper::pages/onboarding.currency_description'))
                    ->placeholder(__('shopper::forms.placeholder.select_currencies'))
                    ->options(fn (Get $get): array => collect($this->currencyOptions)->only($get('currencies') ?? [])->all())
                    ->native(false)
                    ->required()
                    ->rules([
                        static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if (filled($value) && ! in_array($value, $get('currencies') ?? [], false)) {
                                $fail(__('shopper::pages/onboarding.default_currency_must_be_in_currencies'));
                            }
                        },
                    ]),
            ]);
    }

    private function addressStep(): Step
    {
        return Step::make(__('shopper::pages/onboarding.step_two_title'))
            ->schema([
                $this->stepHeader('untitledui-globe-05', 'step_2', 'address_description', 'step_2_description'),
                Grid::make(3)
                    ->schema([
                        TextInput::make('street_address')
                            ->label(__('shopper::forms.label.street_address'))
                            ->placeholder('Jl. Contoh No. 12')
                            ->columnSpan(['lg' => 2])
                            ->maxLength(255)
                            ->required(),
                        TextInput::make('postal_code')
                            ->label(__('shopper::forms.label.postal_code'))
                            ->placeholder('45131')
                            ->maxLength(20)
                            ->required(),
                        TextInput::make('state')
                            ->label(__('shopper::forms.label.state'))
                            ->placeholder('Jawa Barat')
                            ->columnSpan(['lg' => 2])
                            ->maxLength(100),
                        TextInput::make('city')
                            ->label(__('shopper::forms.label.city'))
                            ->placeholder('Cirebon')
                            ->maxLength(100)
                            ->required(),
                        TextInput::make('phone_number')
                            ->label(__('shopper::forms.label.phone_number'))
                            ->tel()
                            ->placeholder('0812 3456 7890')
                            ->columnSpan(['lg' => 2])
                            ->maxLength(30),
                    ]),
            ]);
    }

    private function socialStep(): Step
    {
        return Step::make(__('shopper::pages/onboarding.step_tree_title'))
            ->schema([
                $this->stepHeader('untitledui-share-07', 'step_3', 'social_description', 'step_3_description', __('shopper::forms.label.optional')),
                ...array_map(
                    static fn (string $network): TextInput => TextInput::make("{$network}_link")
                        ->prefix(new HtmlString(Blade::render(<<<'BLADE'
                            <x-dynamic-component :component="'shopper::icons.'.$network" class="size-5 text-gray-400 dark:text-gray-500" aria-hidden="true" />
                        BLADE, ['network' => $network])))
                        ->inlinePrefix()
                        ->label(__('shopper::words.socials.'.$network))
                        ->placeholder("https://{$network}.com/namatoko")
                        ->url()
                        ->maxLength(255),
                    ['facebook', 'instagram', 'twitter'],
                ),
            ]);
    }

    private function stepHeader(string $icon, string $step, string $title, string $description, ?string $optional = null): View
    {
        return View::make('shopper::livewire.components.initialization.partials.step-header')
            ->viewData([
                'icon' => $icon,
                'stepLabel' => __('shopper::pages/onboarding.'.$step),
                'title' => __('shopper::pages/onboarding.'.$title),
                'description' => __('shopper::pages/onboarding.'.$description),
                'optional' => $optional,
            ]);
    }

    /**
     * Indonesia and the rupiah, until something else was stored: checkout sells in rupiah only.
     *
     * @return array{country_id?: int, currencies?: list<int>, default_currency_id?: int}
     */
    private function homeMarket(): array
    {
        $country = Country::query()->where('cca2', 'ID')->value('id');
        $rupiah = Currency::query()->where('code', 'IDR')->value('id');

        return [
            ...($country === null ? [] : ['country_id' => $country]),
            ...($rupiah === null ? [] : ['currencies' => [$rupiah], 'default_currency_id' => $rupiah]),
        ];
    }

    /** @param  array<string, mixed>  $state */
    private function makeFirstWarehouse(array $state): void
    {
        if (Inventory::query()->exists()) {
            return;
        }

        Inventory::query()->create([
            'is_default' => true,
            'name' => $state['name'],
            'code' => Str::slug((string) $state['name']),
            'email' => $state['email'],
            'street_address' => $state['street_address'],
            'postal_code' => $state['postal_code'],
            'city' => $state['city'],
            'phone_number' => $state['phone_number'] ?? null,
            'country_id' => $state['country_id'] ?? null,
        ]);
    }

    private function authorizeSetup(): void
    {
        $user = shopper()->auth()->user();

        abort_unless($user instanceof ShopperUser && ($user->isAdmin() || $user->can('access_setting')), 403);
    }
}
