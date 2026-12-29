<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Resources\Locations\LocationResource;
use App\Support\Settings\SettingsManager;
use App\Support\Storefront\BrandContrast;
use App\Support\Storefront\ContactBarColours;
use App\Support\Storefront\ContactChrome;
use App\Support\TenantFeature;
use BackedEnum;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * "Pasek kontaktu" (Treść): the storefront's contact bar and phone buttons, with a preview of the unsaved state.
 * Same access rule and tenant handling as MenuEditor.
 */
class ContactBarSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhone;

    protected static string|UnitEnum|null $navigationGroup = 'content';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Pasek kontaktu';

    protected static ?string $title = 'Pasek kontaktu';

    protected static ?string $slug = 'pasek-kontaktu';

    protected string $view = 'filament.pages.contact-bar-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        $tenant = TenantFeature::currentTenant();

        return $tenant === null || $tenant->hasModule('website');
    }

    public function getSubheading(): ?string
    {
        return 'Cienki pasek nad nagłówkiem strony i przyciski kontaktu na telefonie.';
    }

    public function mount(): void
    {
        $settings = app(SettingsManager::class);

        // Filled from the accessors: a missing row would hydrate a toggle as off and the next save would keep it off.
        $this->form->fill([
            'enabled' => $settings->isContactBarEnabled(),
            'colour' => $settings->contactBarColour(),
            'custom_colour' => $settings->contactBarCustomColour(),
            'phone_buttons_enabled' => $settings->isContactDockEnabled(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Ustawienia')
                    ->schema([
                        Toggle::make('enabled')
                            ->label('Pasek nad nagłówkiem')
                            ->helperText('Numer telefonu, godziny otwarcia i wybór oddziału nad nagłówkiem strony.')
                            ->live(),

                        Radio::make('colour')
                            ->label('Kolor paska')
                            ->options([
                                ContactBarColours::DARK => 'Ciemny',
                                ContactBarColours::LIGHT => 'Jasny',
                                ContactBarColours::BRAND => 'Kolor firmy',
                                ContactBarColours::CUSTOM => 'Własny kolor',
                            ])
                            ->descriptions([
                                ContactBarColours::BRAND => 'Ten z „Wyglądu marki”, także po jego zmianie.',
                            ])
                            ->required()
                            ->live(),

                        ColorPicker::make('custom_colour')
                            ->label('Własny kolor')
                            ->helperText('Kolor tekstu dobiera się sam, żeby był czytelny.')
                            ->visible(fn (Get $get): bool => $get('colour') === ContactBarColours::CUSTOM)
                            ->required()
                            ->regex('/^#[0-9a-fA-F]{6}\z/')
                            ->validationMessages(['regex' => 'Podaj kolor w postaci #RRGGBB, np. #1d4ed8.'])
                            ->live(debounce: 300),

                        Toggle::make('phone_buttons_enabled')
                            ->label('Przyciski na telefonie')
                            ->helperText('„Zadzwoń” i „Zapytaj” przy dolnej krawędzi ekranu na stronach oferty i treści.')
                            ->live(),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        // Without a company the write would land in the global row every company inherits.
        if (TenantFeature::currentTenant() === null) {
            Notification::make()->title('Nie zapisano: nie wybrano firmy')->danger()->send();

            return;
        }

        $state = $this->form->getState();
        $settings = app(SettingsManager::class);

        $settings->set('contact_bar.enabled', (bool) $state['enabled']);
        $settings->set('contact_bar.colour', (string) $state['colour']);
        $settings->set('contact_bar.phone_buttons_enabled', (bool) $state['phone_buttons_enabled']);

        // The picker is hidden for the other choices; the colour picked earlier stays.
        if (isset($state['custom_colour'])) {
            $settings->set('contact_bar.custom_colour', strtolower((string) $state['custom_colour']));
        }

        Notification::make()->title('Zapisano ustawienia paska kontaktu')->success()->send();
    }

    /**
     * What the storefront would print with the form as it is now. The values are the storefront's own
     * (ContactChrome); the form state is unsaved browser input.
     *
     * @return array<string, mixed>
     */
    public function getPreview(): array
    {
        $settings = app(SettingsManager::class);
        $chrome = ContactChrome::current();

        $branch = $chrome->branch;
        $button = $chrome->switcher || ($branch?->hasPanel ?? false);

        // Made-up values only when the bar would have nothing real to show, and labelled as such.
        $sample = ! ContactChrome::barContent($chrome->phone, $chrome->companyAddress, $button)['computer'];
        $sampleState = __('storefront.hours.open_until', ['time' => '17:00']);

        $colour = $this->data['colour'] ?? null;
        $custom = $this->data['custom_colour'] ?? null;
        $custom = is_string($custom) ? $custom : null;
        $brand = $settings->brandColor();

        return [
            'enabled' => (bool) ($this->data['enabled'] ?? false),
            'phoneButtons' => (bool) ($this->data['phone_buttons_enabled'] ?? false),
            'colours' => ContactBarColours::for(is_string($colour) ? $colour : '', $custom, $brand),
            'colourMissing' => $colour === ContactBarColours::CUSTOM && ! ContactBarColours::isColour($custom),
            'brandButton' => BrandContrast::fill($brand),
            'sample' => $sample,
            'phone' => $sample ? '600 100 200' : $chrome->phone,
            'button' => $sample || $button,
            'name' => $sample ? 'Siedziba główna' : ($branch?->name ?? ($chrome->switcher ? __('storefront.nav.choose_branch') : null)),
            'state' => $sample ? $sampleState : $branch?->hours->state,
            'stateShort' => $sample ? $sampleState : $branch?->hours->stateShort,
            'open' => $sample ? true : $branch?->hours->open,
            'address' => $chrome->companyAddress,
            'canCall' => $sample || $chrome->canCall,
            'canAsk' => $chrome->canAsk,
            'locationsUrl' => LocationResource::getUrl('index'),
        ];
    }
}
