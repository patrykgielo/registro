<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\CategoryTileLayout;
use App\Enums\OrganizationLifecycleState;
use App\Enums\ProductCardStyle;
use App\Filament\Traits\HasGroupedSettings;
use App\Filament\Traits\ValidatesLogoUploads;
use App\Models\Organization;
use App\Models\OrganizationLifecycleLog;
use App\Models\Page as PageModel;
use App\Notifications\OrganizationClosureRequestedNotification;
use App\Notifications\OrganizationClosureWithdrawnNotification;
use App\Services\Sms\SmsService;
use App\Support\Cms\LegalLinks;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\Heroicons;
use App\Support\Media\LogoUploadStorer;
use App\Support\Settings\MailServer;
use App\Support\Settings\RichEditorHtml;
use App\Support\Settings\SettingsManager;
use App\Support\TenantFeature;
use BackedEnum;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * System Settings Page
 *
 * Filament admin page for managing application-wide settings.
 * Settings are grouped into tabs: Booking, Map, Contact, Marketing, Email.
 */
class SystemSettings extends Page implements HasForms
{
    use HasGroupedSettings;
    use InteractsWithForms;
    use ValidatesLogoUploads;

    /**
     * Per-request memo for the current tenant's Organization, used by the
     * account-closure tab closures (status/info/button each re-evaluate on every
     * Livewire render). Private → Livewire never persists it, so it resets each
     * request and always reflects fresh DB state. See closureOrg().
     */
    /**
     * Lifecycle states in which a closure request can be neither filed nor withdrawn. Used inside
     * the UPDATE (not only in a pre-check), so a state change between check and write is refused.
     *
     * @var array<int, string>
     */
    private const CLOSURE_BLOCKING_STATES = ['closing', 'closed'];

    private ?Organization $closureOrgCache = null;

    private bool $closureOrgResolved = false;

    /**
     * Page view.
     */
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-8-tooth';

    /**
     * Navigation group.
     */
    protected static string|UnitEnum|null $navigationGroup = 'settings';

    /**
     * Navigation sort.
     */
    protected static ?int $navigationSort = 1;

    /**
     * Navigation label.
     */
    protected static ?string $navigationLabel = 'Ustawienia systemowe';

    /**
     * Page title.
     */
    protected static ?string $title = 'Ustawienia systemowe';

    /**
     * Page view.
     */
    protected string $view = 'filament.pages.system-settings';

    /**
     * Permission required to access this page.
     */
    protected static ?string $permission = 'settings.manage';

    /**
     * Restrict access to admins and super-admins only.
     * Overrides permission-based authorization for stricter control.
     */
    public static function canAccess(): bool
    {
        return auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false;
    }

    /**
     * Maps settings tab keys to the module required for that tab to be visible.
     * Tabs without an entry are always visible (core settings).
     */
    private const TAB_MODULE_MAP = [
        'booking' => 'bookings',
        'booking_wizard' => 'bookings',
        'map' => 'website',
        'marketing' => 'website',
        'email' => 'communication',
        'sms' => 'communication',
        'cms' => 'website',
        'integrations' => 'website',
        'wypozyczalnia' => 'rentals',
    ];

    /** Settings groups kept in a tab with another key. */
    private const GROUP_TABS = [
        'auth' => 'booking',
        'rentals' => 'wypozyczalnia',
    ];

    /**
     * Determine if a settings tab should be visible for the current tenant.
     * Super-admins (no tenant context) always see all tabs.
     */
    private function isTabVisible(string $tab): bool
    {
        $module = self::TAB_MODULE_MAP[$tab] ?? null;

        if ($module === null) {
            return true;
        }

        $tenant = TenantFeature::currentTenant();

        if ($tenant === null) {
            return true;
        }

        return $tenant->hasModule($module);
    }

    /**
     * Form state data.
     *
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Mount the page and load settings.
     */
    public function mount(): void
    {
        // Flatten settings for form
        $this->form->fill($this->formData());
    }

    /**
     * What the form is filled with.
     *
     * @return array<string, array<string, mixed>>
     */
    private function formData(): array
    {
        // Keys without a stored row come with the value the application uses: a tab save writes all of them.
        $data = $this->groupedSettingsData();

        if (isset($data['cms'])) {
            // The platform's rows are merged in; a legal page id must only ever be this organization's own.
            $tenant = TenantFeature::currentTenant();

            foreach (LegalLinks::KEYS as $key) {
                $data['cms'][$key] = $tenant === null ? null : app(LegalLinks::class)->existingPageId($key, $tenant);
            }
        }

        // Default and seeded texts are plain; the editors need them as HTML.
        foreach (['terms_label', 'rodo_label', 'withdrawal_label', 'deposit_policy_note'] as $key) {
            $data['checkout'][$key] = RichEditorHtml::withBlocks($data['checkout'][$key] ?? null);
        }

        if (isset($data['email'])) {
            // The password is never sent to the browser, nor is the platform's username.
            $server = MailServer::for(TenantFeature::currentTenant());
            $data['email'] = [
                ...$data['email'],
                'smtp_host' => $server->host(),
                'smtp_port' => $server->port(),
                'smtp_encryption' => $server->encryption(),
                'smtp_username' => $server->ownUsername(),
                'smtp_password' => null,
            ];
        }

        return $data;
    }

    /**
     * The mail password belongs to one server and one username. A blank field keeps it only for that
     * pair, or a stored password could be sent to a server of the user's choice.
     */
    protected function beforeSettingsSaved(string $group, array $data): array
    {
        if ($group !== 'email') {
            return $data;
        }

        $server = MailServer::for(TenantFeature::currentTenant());

        if (filled($data['smtp_password']) && blank($data['smtp_username'])) {
            $this->rejectSettingsGroup($group, ['smtp_username' => ['Wpisz użytkownika poczty, do którego należy hasło.']]);
        }

        if (blank($data['smtp_password']) && filled($data['smtp_username'])) {
            if (! $server->hasPasswordFor($data['smtp_host'], $data['smtp_username'])) {
                $this->rejectSettingsGroup($group, ['smtp_password' => ['Wpisz hasło do tego serwera i użytkownika poczty.']]);
            }

            unset($data['smtp_password']);
        }

        if (filled($data['smtp_username'])) {
            return $data;
        }

        // Without a login of its own, a company on the platform's server follows it when it changes. With
        // one, the server is always stored: the password must not follow the platform to another server.
        $inherited = $server->isPlatformServer($data['smtp_host'], $data['smtp_port'], $data['smtp_encryption'])
            ? MailServer::KEYS
            : MailServer::LOGIN_KEYS;

        foreach ($inherited as $key) {
            app(SettingsManager::class)->resetToPlatform("email.{$key}");
        }

        return Arr::except($data, $inherited);
    }

    private function mailPasswordHint(): string
    {
        $server = MailServer::for(TenantFeature::currentTenant());

        return match (true) {
            $server->ownUsername() !== null => 'Hasło jest zapisane. Zostaw puste, aby go nie zmieniać.',
            $server->password() !== null => 'Używane jest konto pocztowe platformy. Wpisz użytkownika i hasło, aby użyć własnego.',
            default => 'Hasło nie jest zapisane.',
        };
    }

    /**
     * The settings groups of the visible tabs, with their labels and validation rules.
     *
     * @return array<string, array{label: string, rules: array<string, string|array>}>
     */
    protected function getSettingsGroups(): array
    {
        $groups = [
            'general' => [
                'label' => 'Ustawienia ogólne zapisane',
                'rules' => [
                    'app_name' => ['required', 'string', 'max:100'],
                    'vat_rate' => ['nullable', 'integer', 'min:0', 'max:100'],
                ],
            ],
            'booking' => [
                'label' => 'Ustawienia rezerwacji zapisane',
                'rules' => [
                    'booking_enabled' => ['nullable', 'boolean'],
                    'business_hours_start' => ['required', 'date_format:H:i'],
                    'business_hours_end' => ['required', 'date_format:H:i'],
                    'slot_interval_minutes' => ['required', 'integer', 'min:15', 'max:120'],
                    'advance_booking_hours' => ['required', 'integer', 'min:1'],
                    'cancellation_hours' => ['required', 'integer', 'min:1'],
                    'max_service_duration_minutes' => ['required', 'integer', 'min:60'],
                ],
            ],
            'auth' => [
                'label' => 'Ustawienia autoryzacji zapisane',
                'rules' => [
                    'registration_enabled' => ['nullable', 'boolean'],
                ],
            ],
            'booking_wizard' => [
                'label' => 'Ustawienia systemu rezerwacji zapisane',
                'rules' => [
                    'before_visit_items' => ['nullable', 'array'],
                    'before_visit_items.*.item' => ['required_with:before_visit_items', 'string', 'max:500'],
                    'service_location_types' => ['nullable', 'array'],
                    'service_location_types.*.name' => ['required', 'string', 'max:100'],
                    'service_location_types.*.icon' => ['nullable', 'string', 'max:50'],
                    'service_location_types.*.description' => ['nullable', 'string', 'max:200'],
                ],
            ],
            'map' => [
                'label' => 'Ustawienia mapy zapisane',
                'rules' => [
                    'default_latitude' => ['required', 'numeric'],
                    'default_longitude' => ['required', 'numeric'],
                    'default_zoom' => ['required', 'integer', 'min:1', 'max:20'],
                    'country_code' => ['required', 'string', 'size:2'],
                    'map_id' => ['nullable', 'string', 'max:255'],
                    'debug_panel_enabled' => ['nullable', 'boolean'],
                ],
            ],
            'contact' => [
                'label' => 'Ustawienia kontaktowe zapisane',
                'rules' => [
                    'email' => ['required', 'email'],
                    'phone' => ['required', 'string'],
                    'address_line' => ['required', 'string'],
                    'city' => ['required', 'string'],
                    'postal_code' => ['required', 'string'],
                ],
            ],
            'appearance' => [
                'label' => 'Ustawienia wyglądu zapisane',
                'rules' => [
                    'header_logo' => ['nullable'],
                    'footer_logo' => ['nullable'],
                    'logo_alt' => ['nullable', 'string', 'max:100'],
                    'product_card_style' => ['nullable', 'string', 'in:'.implode(',', array_keys(ProductCardStyle::options()))],
                    'category_tile_layout' => ['nullable', 'string', 'in:'.implode(',', array_keys(CategoryTileLayout::options()))],
                ],
            ],
            'marketing' => [
                'label' => 'Ustawienia marketingowe zapisane',
                'rules' => [
                    'hero_title' => ['required', 'string', 'max:100'],
                    'hero_subtitle' => ['required', 'string', 'max:200'],
                    'services_heading' => ['required', 'string'],
                    'services_subheading' => ['required', 'string'],
                    'features_heading' => ['required', 'string'],
                    'features_subheading' => ['required', 'string'],
                    'features' => ['nullable', 'array'],
                    'features.*.title' => ['required_with:features', 'string'],
                    'features.*.description' => ['required_with:features', 'string'],
                    'cta_heading' => ['required', 'string'],
                    'cta_subheading' => ['required', 'string'],
                    'important_info_heading' => ['required', 'string'],
                    'important_info_points' => ['nullable', 'array'],
                    'important_info_points.*.point' => ['required_with:important_info_points', 'string'],
                ],
            ],
            'email' => [
                'label' => 'Ustawienia email zapisane',
                'rules' => [
                    'smtp_host' => ['required', 'string'],
                    'smtp_port' => ['required', 'integer'],
                    'smtp_encryption' => ['required', 'in:tls,ssl'],
                    'smtp_username' => ['nullable', 'string'],
                    'smtp_password' => ['nullable', 'string'],
                    'from_name' => ['required', 'string'],
                    'from_address' => ['required', 'email'],
                    'retry_attempts' => ['required', 'integer', 'min:1', 'max:5'],
                    'backoff_seconds' => ['required', 'integer', 'min:30'],
                    'admin_digest_enabled' => ['nullable', 'boolean'],
                ],
            ],
            'sms' => [
                'label' => 'Ustawienia SMS zapisane',
                'rules' => [
                    'enabled' => ['nullable', 'boolean'],
                    'service' => ['required', 'in:pl,com'],
                    'sender_name' => ['required', 'string', 'max:11'],
                    'test_mode' => ['nullable', 'boolean'],
                    'send_booking_confirmation' => ['nullable', 'boolean'],
                    'send_admin_confirmation' => ['nullable', 'boolean'],
                    'daily_limit' => ['required', 'integer', 'min:1', 'max:100000'],
                    'monthly_limit' => ['required', 'integer', 'min:1', 'max:1000000'],
                    'alert_threshold' => ['required', 'integer', 'min:1', 'max:100'],
                    'alert_email' => ['required', 'email'],
                ],
            ],
            'cms' => [
                'label' => 'Ustawienia CMS zapisane',
                'rules' => [
                    'homepage_page_id' => ['required', 'integer', $this->ownPageExistsRule()],
                    LegalLinks::PRIVACY => ['nullable', 'integer', $this->ownPageExistsRule()],
                    LegalLinks::TERMS => ['nullable', 'integer', $this->ownPageExistsRule()],
                    'footer_column_title' => ['nullable', 'string', 'max:50'],
                ],
            ],
            'checkout' => [
                'label' => 'Ustawienia checkout zapisane',
                'rules' => [
                    'terms_label' => ['nullable', 'string', 'max:5000'],
                    'rodo_label' => ['nullable', 'string', 'max:5000'],
                    'withdrawal_label' => ['nullable', 'string', 'max:5000'],
                    'deposit_policy_note' => ['nullable', 'string', 'max:2000'],
                    'inquiry_email' => ['nullable', 'email', 'max:255'],
                    'inquiry_retention_months' => ['nullable', 'integer', 'min:'.config('retention.inquiry_months_min'), 'max:'.config('retention.inquiry_months_max')],
                    'settlement_online_enabled' => ['nullable', 'boolean'],
                    'settlement_offline_enabled' => ['nullable', 'boolean'],
                    'offline_reservation_hold_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
                    'pesel_required' => ['nullable', 'boolean'],
                ],
            ],
            'integrations' => [
                'label' => 'Ustawienia integracji zapisane',
                'rules' => [
                    'gtm_enabled' => ['nullable', 'boolean'],
                    'gtm_container_id' => ['nullable', 'string', 'max:20', 'regex:/^GTM-[A-Z0-9]+$/'],
                ],
            ],
            'rentals' => [
                'label' => 'Ustawienia wypożyczalni',
                'rules' => [
                    'rental_extension_enabled' => ['nullable', 'boolean'],
                ],
            ],
        ];

        return array_filter(
            $groups,
            fn (string $group): bool => $this->isTabVisible(self::GROUP_TABS[$group] ?? $group),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Hidden tabs are left out, not hidden: a hidden field still puts its name into the page state.
     *
     * @return array<int, Tabs\Tab>
     */
    private function visibleTabs(): array
    {
        $tabs = [
            'ogolne' => $this->generalTab(...),
            'booking' => $this->bookingTab(...),
            'booking_wizard' => $this->bookingWizardTab(...),
            'map' => $this->mapTab(...),
            'contact' => $this->contactTab(...),
            'wyglad' => $this->appearanceTab(...),
            'marketing' => $this->marketingTab(...),
            'email' => $this->emailTab(...),
            'sms' => $this->smsTab(...),
            'cms' => $this->cmsTab(...),
            'integrations' => $this->integrationsTab(...),
            'checkout' => $this->checkoutTab(...),
            'wypozyczalnia' => $this->rentalsTab(...),
            'account_closure' => $this->accountClosureTab(...),
        ];

        return array_values(array_map(
            fn (Closure $tab): Tabs\Tab => $tab(),
            array_filter($tabs, $this->isTabVisible(...), ARRAY_FILTER_USE_KEY),
        ));
    }

    /**
     * Define the form schema.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Settings')
                    ->tabs($this->visibleTabs())
                    ->persistTabInQueryString('tab')
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    /**
     * General settings tab.
     */
    private function generalTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Ogólne')
            ->id('ogolne')
            ->key('ogolne')
            ->icon('heroicon-o-building-storefront')
            ->schema([
                Section::make('Nazwa aplikacji')
                    ->description('Nazwa wyświetlana w powiadomieniach SMS/Email oraz w szablonach')
                    ->schema([
                        TextInput::make('general.app_name')
                            ->label('Nazwa aplikacji')
                            ->required()
                            ->maxLength(100)
                            ->placeholder('Registro')
                            ->helperText('Nazwa używana w szablonach wiadomości jako {{app_name}}'),

                        TextInput::make('general.vat_rate')
                            ->label('Stawka VAT (%)')
                            ->numeric()
                            ->suffix('%')
                            ->minValue(0)
                            ->maxValue(100)
                            ->helperText('Używana do wyświetlania ceny netto przy produktach. Puste pole oznacza 23%.'),
                    ]),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveGeneral')
                        ->label('Zapisz ustawienia')
                        ->action('saveGeneralSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Booking settings tab.
     */
    private function bookingTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Booking')
            ->id('booking')
            ->key('booking')
            ->schema([
                Section::make('Dostępność systemu')
                    ->description('Włącz/wyłącz rezerwację online i rejestrację użytkowników')
                    ->schema([
                        Toggle::make('booking.booking_enabled')
                            ->label('Rezerwacja online aktywna')
                            ->helperText('Wyłączenie zamieni przyciski "Zarezerwuj" na "Skontaktuj się z nami" z numerem telefonu. Bezpośredni dostęp do rezerwacji będzie przekierowywał na stronę główną.'),
                        Toggle::make('auth.registration_enabled')
                            ->label('Rejestracja nowych użytkowników')
                            ->helperText('Wyłączenie ukryje formularz rejestracji i zablokuje dostęp do /register. Logowanie istniejących kont nadal działa.'),
                    ])
                    ->icon('heroicon-o-power'),

                Section::make('Business Hours')
                    ->description('Configure your business operating hours')
                    ->schema([
                        TextInput::make('booking.business_hours_start')
                            ->label('Business Hours Start')
                            ->type('time')
                            ->required()
                            ->helperText('Opening time (HH:MM format)'),

                        TextInput::make('booking.business_hours_end')
                            ->label('Business Hours End')
                            ->type('time')
                            ->required()
                            ->helperText('Closing time (HH:MM format)'),
                    ])
                    ->columns(2),

                Section::make('Booking Rules')
                    ->description('Configure booking and cancellation policies')
                    ->schema([
                        TextInput::make('booking.slot_interval_minutes')
                            ->label('Slot Interval (minutes)')
                            ->numeric()
                            ->required()
                            ->minValue(15)
                            ->maxValue(120)
                            ->helperText('Time interval between available slots'),

                        TextInput::make('booking.advance_booking_hours')
                            ->label('Advance Booking (hours)')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->helperText('Minimum hours in advance for booking'),

                        TextInput::make('booking.cancellation_hours')
                            ->label('Cancellation Window (hours)')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->helperText('Hours before appointment for free cancellation'),

                        TextInput::make('booking.max_service_duration_minutes')
                            ->label('Max Service Duration (minutes)')
                            ->numeric()
                            ->required()
                            ->minValue(60)
                            ->helperText('Maximum duration for a single service'),
                    ])
                    ->columns(2),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveBooking')
                        ->label('Zapisz ustawienia')
                        ->action('saveBookingSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Booking wizard settings tab.
     */
    private function bookingWizardTab(): Tabs\Tab
    {
        return Tabs\Tab::make('System rezerwacji')
            ->id('system-rezerwacji')
            ->key('system-rezerwacji')
            ->icon('heroicon-o-calendar-days')
            ->schema([
                Section::make('Przed wizytą')
                    ->description('Lista informacji wyświetlanych klientowi po potwierdzeniu rezerwacji')
                    ->schema([
                        Repeater::make('booking_wizard.before_visit_items')
                            ->label('Punkty listy "Przed wizytą"')
                            ->simple(
                                TextInput::make('item')
                                    ->label('Punkt listy')
                                    ->required()
                            )
                            ->defaultItems(4)
                            ->addActionLabel('Dodaj punkt')
                            ->helperText('Te informacje będą wyświetlane na ekranie potwierdzenia rezerwacji'),
                    ]),

                Section::make('Typy lokalizacji serwisu')
                    ->description('Opcje miejsca postoju pojazdu podczas realizacji usługi (np. rodzaj parkingu)')
                    ->schema([
                        Repeater::make('booking_wizard.service_location_types')
                            ->label('Typy lokalizacji')
                            ->schema([
                                TextInput::make('name')
                                    ->label('Nazwa')
                                    ->required()
                                    ->maxLength(100)
                                    ->placeholder('np. Parking podziemny'),

                                Select::make('icon')
                                    ->label('Ikona Heroicon')
                                    ->options(fn () => self::getHeroiconOptions())
                                    ->afterStateHydrated(fn (Select $component, mixed $state) => $component->state(Heroicons::repair($state, 'o')))
                                    ->getSearchResultsUsing(function (string $search): array {
                                        $allOptions = self::getHeroiconOptions();
                                        $search = strtolower($search);

                                        return collect($allOptions)
                                            ->filter(fn ($label, $value) => str_contains(strtolower($value), $search)
                                                    || str_contains(strtolower($label), $search)
                                            )
                                            ->take(50)
                                            ->toArray();
                                    })
                                    ->searchable()
                                    ->default('map-pin')
                                    ->hintAction(
                                        \Filament\Actions\Action::make('browseIcons')
                                            ->label('Przeglądaj ikony')
                                            ->icon('heroicon-o-arrow-top-right-on-square')
                                            ->url('https://heroicons.com', shouldOpenInNewTab: true)
                                    )
                                    ->helperText('Wyszukaj po nazwie (np. "building" lub "shield") • Używaj ikon "Outline"'),

                                Textarea::make('description')
                                    ->label('Opis (opcjonalny)')
                                    ->maxLength(200)
                                    ->rows(2)
                                    ->placeholder('np. Wymagany kod dostępu do garażu'),
                            ])
                            ->columns(1)
                            ->itemLabel(fn (array $state): ?string => $state['name'] ?? 'Nowa opcja')
                            ->collapsible()
                            ->collapsed()
                            ->reorderable()
                            ->addActionLabel('Dodaj typ lokalizacji')
                            ->defaultItems(0)
                            ->helperText('Klient wybierze jeden z tych typów w kroku 3 rezerwacji (po zatwierdzeniu lokalizacji)'),
                    ]),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveBookingWizard')
                        ->label('Zapisz ustawienia')
                        ->action('saveBookingWizardSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Map settings tab.
     */
    private function mapTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Map')
            ->id('mapa')
            ->key('mapa')
            ->schema([
                Section::make('Google Maps Configuration')
                    ->description('Configure Google Maps integration')
                    ->schema([
                        TextInput::make('map.default_latitude')
                            ->label('Default Latitude')
                            ->numeric()
                            ->required()
                            ->helperText('Default map center latitude'),

                        TextInput::make('map.default_longitude')
                            ->label('Default Longitude')
                            ->numeric()
                            ->required()
                            ->helperText('Default map center longitude'),

                        TextInput::make('map.default_zoom')
                            ->label('Default Zoom Level')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->maxValue(20)
                            ->helperText('Default map zoom (1-20)'),

                        TextInput::make('map.country_code')
                            ->label('Country Code')
                            ->maxLength(2)
                            ->required()
                            ->helperText('Two-letter country code (e.g., "pl")'),

                        TextInput::make('map.map_id')
                            ->label('Map ID')
                            ->maxLength(255)
                            ->helperText('Google Cloud Map ID (optional)'),

                        Toggle::make('map.debug_panel_enabled')
                            ->label('Debug Panel Enabled')
                            ->helperText('Show debug panel in booking wizard'),
                    ])
                    ->columns(2),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveMap')
                        ->label('Zapisz ustawienia')
                        ->action('saveMapSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Contact settings tab.
     */
    private function contactTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Contact')
            ->id('kontakt')
            ->key('kontakt')
            ->schema([
                Section::make('Business Contact Information')
                    ->description('Your business contact details')
                    ->schema([
                        TextInput::make('contact.email')
                            ->label('Contact Email')
                            ->email()
                            ->required()
                            ->helperText('Public contact email'),

                        TextInput::make('contact.phone')
                            ->label('Phone Number')
                            ->tel()
                            ->required()
                            ->helperText('Contact phone number'),

                        TextInput::make('contact.address_line')
                            ->label('Address Line')
                            ->required()
                            ->helperText('Street address'),

                        TextInput::make('contact.city')
                            ->label('City')
                            ->required(),

                        TextInput::make('contact.postal_code')
                            ->label('Postal Code')
                            ->required(),
                    ])
                    ->columns(2),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveContact')
                        ->label('Zapisz ustawienia')
                        ->action('saveContactSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Appearance settings tab.
     */
    private function appearanceTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Wygląd')
            ->id('wyglad')
            ->key('wyglad')
            ->icon('heroicon-o-swatch')
            ->schema([
                Section::make('Header')
                    ->description('Logo wyświetlane w nawigacji')
                    ->schema([
                        FileUpload::make('appearance.header_logo')
                            ->label('Logo nagłówka')
                            ->disk('public')
                            ->directory('settings/logos')
                            ->visibility('public')
                            ->image()
                            ->acceptedFileTypes(['image/svg+xml', 'image/png', 'image/webp', 'image/jpeg'])
                            ->maxSize(LogoUploadStorer::MAX_KILOBYTES)
                            ->imagePreviewHeight('80')
                            ->helperText('Logo dla nagłówka. SVG, PNG, WebP lub JPEG, max '.LogoUploadStorer::maxSizeLabel().'.')
                            ->saveUploadedFileUsing(fn (TemporaryUploadedFile $file, FileUpload $component): string => app(LogoUploadStorer::class)->store($file, $component->getStatePath())),
                    ]),

                Section::make('Footer')
                    ->description('Logo wyświetlane w stopce')
                    ->schema([
                        FileUpload::make('appearance.footer_logo')
                            ->label('Logo stopki')
                            ->disk('public')
                            ->directory('settings/logos')
                            ->visibility('public')
                            ->image()
                            ->acceptedFileTypes(['image/svg+xml', 'image/png', 'image/webp', 'image/jpeg'])
                            ->maxSize(LogoUploadStorer::MAX_KILOBYTES)
                            ->imagePreviewHeight('80')
                            ->helperText('Logo dla stopki. SVG, PNG, WebP lub JPEG, max '.LogoUploadStorer::maxSizeLabel().'.')
                            ->saveUploadedFileUsing(fn (TemporaryUploadedFile $file, FileUpload $component): string => app(LogoUploadStorer::class)->store($file, $component->getStatePath())),
                    ]),

                Section::make('Tekst alternatywny')
                    ->schema([
                        TextInput::make('appearance.logo_alt')
                            ->label('Alt text logo')
                            ->maxLength(100)
                            ->helperText('Dla dostępności. Domyślnie: nazwa aplikacji.'),
                    ]),

                Section::make('Kafelki produktów')
                    ->description('Wygląd kafelków na listach produktów i w blokach „Siatka treści”. Blok może wybrać własny styl.')
                    ->schema([
                        Radio::make('appearance.product_card_style')
                            ->label('Styl kafelków produktów')
                            ->options(ProductCardStyle::options())
                            ->descriptions(ProductCardStyle::descriptions())
                            // `->default()` is not consulted on this page: show what a missing row means.
                            ->afterStateHydrated(fn (Radio $component, mixed $state) => $component->state(
                                ProductCardStyle::resolve(is_string($state) ? $state : null)->value,
                            )),
                    ]),

                Section::make('Kafle kategorii')
                    ->description('Kategorie na stronie wypożyczalni.')
                    // Hidden fields are still saved with their loaded value, so the choice survives.
                    ->visible(fn (): bool => app(SettingsManager::class)->isRentalEnabled())
                    ->schema([
                        Radio::make('appearance.category_tile_layout')
                            ->label('Układ kafli kategorii')
                            ->options(CategoryTileLayout::options())
                            ->descriptions(CategoryTileLayout::descriptions())
                            // `->default()` is not consulted on this page: show what a missing row means.
                            ->afterStateHydrated(fn (Radio $component, mixed $state) => $component->state(
                                CategoryTileLayout::resolve(is_string($state) ? $state : null)->value,
                            )),
                    ]),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveAppearance')
                        ->label('Zapisz ustawienia')
                        ->action('saveAppearanceSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Marketing settings tab.
     */
    private function marketingTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Marketing')
            ->id('marketing')
            ->key('marketing')
            ->schema([
                Section::make('Hero Section')
                    ->description('Homepage hero section content')
                    ->schema([
                        TextInput::make('marketing.hero_title')
                            ->label('Hero Title')
                            ->required()
                            ->maxLength(100),

                        Textarea::make('marketing.hero_subtitle')
                            ->label('Hero Subtitle')
                            ->required()
                            ->maxLength(200)
                            ->rows(2),
                    ]),

                Section::make('Services Section')
                    ->description('Services section headings')
                    ->schema([
                        TextInput::make('marketing.services_heading')
                            ->label('Services Heading')
                            ->required(),

                        TextInput::make('marketing.services_subheading')
                            ->label('Services Subheading')
                            ->required(),
                    ])
                    ->columns(2),

                Section::make('Features Section')
                    ->description('Features section content')
                    ->schema([
                        TextInput::make('marketing.features_heading')
                            ->label('Features Heading')
                            ->required(),

                        TextInput::make('marketing.features_subheading')
                            ->label('Features Subheading')
                            ->required(),

                        Repeater::make('marketing.features')
                            ->label('Features')
                            ->schema([
                                TextInput::make('title')
                                    ->label('Feature Title')
                                    ->required(),

                                Textarea::make('description')
                                    ->label('Feature Description')
                                    ->required()
                                    ->rows(2),
                            ])
                            ->columns(2)
                            ->defaultItems(3)
                            ->addActionLabel('Add Feature')
                            ->collapsible(),
                    ]),

                Section::make('Call to Action')
                    ->description('CTA section content')
                    ->schema([
                        TextInput::make('marketing.cta_heading')
                            ->label('CTA Heading')
                            ->required(),

                        TextInput::make('marketing.cta_subheading')
                            ->label('CTA Subheading')
                            ->required(),
                    ])
                    ->columns(2),

                Section::make('Important Information')
                    ->description('Important info section')
                    ->schema([
                        TextInput::make('marketing.important_info_heading')
                            ->label('Important Info Heading')
                            ->required(),

                        Repeater::make('marketing.important_info_points')
                            ->label('Info Points')
                            ->simple(
                                TextInput::make('point')
                                    ->label('Info Point')
                                    ->required()
                            )
                            ->defaultItems(3)
                            ->addActionLabel('Add Point'),
                    ]),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveMarketing')
                        ->label('Zapisz ustawienia')
                        ->action('saveMarketingSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Email settings tab.
     */
    private function emailTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Email')
            ->id('email')
            ->key('email')
            ->schema([
                Section::make('SMTP Configuration')
                    ->description('Configure SMTP server for sending emails')
                    ->schema([
                        TextInput::make('email.smtp_host')
                            ->label('SMTP Host')
                            ->required()
                            ->helperText('SMTP server hostname (e.g., smtp.gmail.com)'),

                        TextInput::make('email.smtp_port')
                            ->label('SMTP Port')
                            ->numeric()
                            ->required()
                            ->helperText('SMTP port (587 for TLS, 465 for SSL)'),

                        Select::make('email.smtp_encryption')
                            ->label('Encryption')
                            ->options([
                                'tls' => 'TLS',
                                'ssl' => 'SSL',
                            ])
                            ->required()
                            ->helperText('Encryption protocol'),

                        TextInput::make('email.smtp_username')
                            ->label('SMTP Username')
                            ->helperText('SMTP authentication username (usually email)'),

                        TextInput::make('email.smtp_password')
                            ->label('SMTP Password')
                            ->password()
                            ->revealable()
                            // Or the browser fills in the panel password, and saving stores it.
                            ->autocomplete('new-password')
                            ->helperText(fn (): string => $this->mailPasswordHint()),
                    ])
                    ->columns(2),

                Section::make('Email Settings')
                    ->description('Configure sender information and retry behavior')
                    ->schema([
                        TextInput::make('email.from_name')
                            ->label('From Name')
                            ->required()
                            ->helperText('Display name for outgoing emails'),

                        TextInput::make('email.from_address')
                            ->label('From Address')
                            ->email()
                            ->required()
                            ->helperText('Email address for outgoing emails'),

                        TextInput::make('email.retry_attempts')
                            ->label('Retry Attempts')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->maxValue(5)
                            ->helperText('Number of retry attempts for failed emails'),

                        TextInput::make('email.backoff_seconds')
                            ->label('Backoff Seconds')
                            ->numeric()
                            ->required()
                            ->minValue(30)
                            ->helperText('Seconds to wait between retry attempts'),
                    ])
                    ->columns(2),

                Section::make('Notification Settings')
                    ->description('Reminder settings are managed in Reminder Config panel')
                    ->schema([
                        Toggle::make('email.admin_digest_enabled')
                            ->label('Admin Digest Enabled')
                            ->helperText('Send daily digest to admins'),
                    ])
                    ->columns(2),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveEmail')
                        ->label('Zapisz ustawienia')
                        ->action('saveEmailSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),

                    \Filament\Actions\Action::make('testEmail')
                        ->label('Testuj połączenie')
                        ->color('gray')
                        ->icon('heroicon-o-paper-airplane')
                        ->action('testEmailConnection')
                        ->requiresConfirmation()
                        ->modalHeading('Test połączenia email')
                        ->modalDescription('Wyślemy testowy email na Twój adres. Kontynuować?')
                        ->modalSubmitActionLabel('Wyślij testowy email'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * SMS settings tab.
     */
    private function smsTab(): Tabs\Tab
    {
        return Tabs\Tab::make('SMS')
            ->id('sms')
            ->key('sms')
            ->schema([
                Section::make('SMSAPI Configuration')
                    ->description('Configure SMSAPI.pl integration for sending SMS')
                    ->schema([
                        Toggle::make('sms.enabled')
                            ->label('SMS Enabled')
                            ->helperText('Enable or disable SMS notifications globally'),

                        Placeholder::make('api_token_info')
                            ->label('API Token')
                            ->content('⚙️ Configure SMSAPI_TOKEN in .env file for security')
                            ->helperText('API token is no longer stored in database for security reasons. Set SMSAPI_TOKEN in your .env file.'),

                        Select::make('sms.service')
                            ->label('Service')
                            ->options([
                                'pl' => 'SMSAPI.pl (Poland)',
                                'com' => 'SMSAPI.com (International)',
                            ])
                            ->required()
                            ->helperText('SMSAPI service endpoint'),

                        TextInput::make('sms.sender_name')
                            ->label('Sender Name')
                            ->maxLength(11)
                            ->required()
                            ->helperText('Max 11 characters, alphanumeric'),

                        Toggle::make('sms.test_mode')
                            ->label('Test Mode (Sandbox)')
                            ->helperText('Send SMS in test mode (no actual delivery)'),
                    ])
                    ->columns(2),

                Section::make('SMS Notification Settings')
                    ->description('Event-driven SMS. Reminders are managed in Reminder Config panel.')
                    ->schema([
                        Toggle::make('sms.send_booking_confirmation')
                            ->label('Booking Confirmation')
                            ->helperText('Send SMS when customer creates appointment'),

                        Toggle::make('sms.send_admin_confirmation')
                            ->label('Admin Confirmation')
                            ->helperText('Send SMS when admin confirms appointment'),
                    ])
                    ->columns(2),

                Section::make('SMS Cost Control')
                    ->description('Spending limits and alerts to control SMS costs')
                    ->schema([
                        TextInput::make('sms.daily_limit')
                            ->label('Daily SMS Limit')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(100000)
                            ->default(500)
                            ->required()
                            ->helperText('Maximum SMS messages per day (also configurable via SMS_DAILY_LIMIT in .env)'),

                        TextInput::make('sms.monthly_limit')
                            ->label('Monthly SMS Limit')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(1000000)
                            ->default(10000)
                            ->required()
                            ->helperText('Maximum SMS messages per month (also configurable via SMS_MONTHLY_LIMIT in .env)'),

                        TextInput::make('sms.alert_threshold')
                            ->label('Alert Threshold (%)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(100)
                            ->default(80)
                            ->suffix('%')
                            ->required()
                            ->helperText('Send alert email when reaching this percentage of daily/monthly limit'),

                        TextInput::make('sms.alert_email')
                            ->label('Alert Email')
                            ->email()
                            ->default('admin@example.com')
                            ->required()
                            ->helperText('Email address for cost alerts (also configurable via SMS_ALERT_EMAIL in .env)'),
                    ])
                    ->columns(2),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveSms')
                        ->label('Zapisz ustawienia')
                        ->action('saveSmsSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),

                    \Filament\Actions\Action::make('testSms')
                        ->label('Testuj połączenie')
                        ->color('gray')
                        ->icon('heroicon-o-device-phone-mobile')
                        ->action('testSmsConnection')
                        ->requiresConfirmation()
                        ->modalHeading('Test połączenia SMS')
                        ->modalDescription('Wyślemy testowy SMS na Twój numer telefonu. Kontynuować?')
                        ->modalSubmitActionLabel('Wyślij testowy SMS'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * CMS settings tab.
     */
    private function cmsTab(): Tabs\Tab
    {
        return Tabs\Tab::make('CMS')
            ->id('cms')
            ->key('cms')
            ->schema([
                Section::make('Homepage Settings')
                    ->description('Configure which page displays as homepage')
                    ->schema([
                        Select::make('cms.homepage_page_id')
                            ->label('Homepage')
                            ->options(PageModel::published()->pluck('title', 'id'))
                            ->searchable()
                            ->required()
                            ->helperText('Select which page displays at / (root URL). Page must have slug="/"'),

                        Placeholder::make('homepage_info')
                            ->label('Current Homepage')
                            ->content(function ($get) {
                                $pageId = $get('cms.homepage_page_id');
                                if (! $pageId) {
                                    return 'No homepage set';
                                }
                                $page = PageModel::find($pageId);

                                return $page ? "/{$page->slug} → /" : 'Page not found';
                            }),
                    ]),

                Section::make('Dokumenty prawne w stopce')
                    ->description('Linki na dole każdej strony sklepu')
                    ->schema([
                        $this->legalPageSelect(LegalLinks::PRIVACY, 'Strona z polityką prywatności', 'Polityka prywatności'),
                        $this->legalPageSelect(LegalLinks::TERMS, 'Strona z regulaminem', 'Regulamin'),
                    ]),

                Section::make('Footer')
                    ->description('Konfiguracja stopki strony')
                    ->schema([
                        TextInput::make('cms.footer_column_title')
                            ->label('Tytuł kolumny linków w stopce')
                            ->placeholder('Nawigacja')
                            ->maxLength(50)
                            ->helperText('Nagłówek kolumny z linkami w stopce. Domyślnie: "Nawigacja"'),
                    ]),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveCms')
                        ->label('Zapisz ustawienia')
                        ->action('saveCmsSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    private function legalPageSelect(string $key, string $label, string $linkName): Select
    {
        return Select::make('cms.'.$key)
            ->label($label)
            ->options(fn (): array => $this->legalPageOptions())
            ->searchable()
            ->live()
            ->helperText(fn (Get $get): string => $this->legalPageHelp($get('cms.'.$key), $linkName));
    }

    /**
     * @return array<int, string> every page of this organization, drafts marked
     */
    private function legalPageOptions(): array
    {
        $tenant = TenantFeature::currentTenant();

        if ($tenant === null) {
            return [];
        }

        return once(fn (): array => PageModel::withoutGlobalScope('organization')
            ->where('organization_id', $tenant->id)
            ->orderBy('title')
            ->get(['id', 'title', 'published_at'])
            ->mapWithKeys(fn (PageModel $page): array => [
                $page->id => $page->published_at?->lte(now()) ? $page->title : $page->title.' (nieopublikowana)',
            ])
            ->all());
    }

    private function legalPageHelp(mixed $pageId, string $linkName): string
    {
        $tenant = TenantFeature::currentTenant();
        $ref = LinkRef::fromMixed(['type' => LinkRef::PAGE, 'id' => $pageId]);

        if ($tenant === null || $ref === null) {
            return "Puste pole: po zapisaniu w stopce nie ma linku „{$linkName}”.";
        }

        $resolution = app(LinkResolver::class)->resolve($ref, $tenant);

        return $resolution->isOk()
            ? "Po zapisaniu link „{$linkName}” jest widoczny w stopce. Wyczyść pole, aby go usunąć."
            : "Po zapisaniu link „{$linkName}” nie będzie widoczny w stopce, bo {$resolution->reason}.";
    }

    private function ownPageExistsRule(): Exists
    {
        return Rule::exists('pages', 'id')->where('organization_id', TenantFeature::currentTenant()?->id ?? 0);
    }

    /**
     * Integrations settings tab (GTM, Analytics, etc.).
     */
    private function integrationsTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Integrations')
            ->id('integracje')
            ->key('integracje')
            ->icon('heroicon-o-puzzle-piece')
            ->schema([
                Section::make('Google Tag Manager')
                    ->description('Configure GTM for analytics, marketing pixels, and cookie consent')
                    ->schema([
                        Toggle::make('integrations.gtm_enabled')
                            ->label('Enable GTM')
                            ->helperText('Enable Google Tag Manager on frontend pages'),

                        TextInput::make('integrations.gtm_container_id')
                            ->label('Container ID')
                            ->placeholder('GTM-XXXXXX')
                            ->maxLength(20)
                            ->regex('/^GTM-[A-Z0-9]+$/')
                            ->helperText('Your GTM Container ID (format: GTM-XXXXXX)')
                            ->requiredWith('integrations.gtm_enabled'),

                        Placeholder::make('gtm_info')
                            ->label('Setup Instructions')
                            ->content('
                                1. Create GTM account at tagmanager.google.com
                                2. Create a new container for your website
                                3. Copy the Container ID (GTM-XXXXXX) and paste above
                                4. In GTM, add CookieYes Community Template for GDPR cookie consent
                                5. Configure Consent Mode v2 for analytics/marketing tags
                            ')
                            ->columnSpanFull(),

                        Placeholder::make('gtm_status')
                            ->label('Status')
                            ->content(function ($get) {
                                $enabled = $get('integrations.gtm_enabled');
                                $containerId = $get('integrations.gtm_container_id');

                                if (! $enabled) {
                                    return '⚪ GTM is disabled';
                                }

                                if (empty($containerId)) {
                                    return '🟡 GTM enabled but no Container ID set';
                                }

                                if (! preg_match('/^GTM-[A-Z0-9]+$/', $containerId)) {
                                    return '🔴 Invalid Container ID format';
                                }

                                return '🟢 GTM is active with container: '.$containerId;
                            })
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Cookie Consent (via GTM)')
                    ->description('Cookie consent is managed through GTM using CookieYes')
                    ->schema([
                        Placeholder::make('cookie_consent_info')
                            ->content('
                                Cookie consent banner is configured in Google Tag Manager:

                                1. In GTM, go to Templates → Search Gallery
                                2. Search for "CookieYes" and add the template
                                3. Create a new tag using CookieYes template
                                4. Set trigger to "All Pages"
                                5. Configure Consent Mode v2 default state (denied)
                                6. Publish your GTM container

                                Benefits of GTM-based consent:
                                • Centralized management of all tracking scripts
                                • Native Consent Mode v2 integration
                                • No additional npm packages needed
                                • Easy updates without code deployment
                            ')
                            ->columnSpanFull(),
                    ]),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveIntegrations')
                        ->label('Zapisz ustawienia')
                        ->action('saveIntegrationsSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Save general settings.
     */
    public function saveGeneralSettings(): void
    {
        $this->saveSettingsGroup('general');
    }

    /**
     * Save booking settings (including auth toggle from "Dostępność systemu" section).
     */
    public function saveBookingSettings(): void
    {
        $this->saveSettingsGroup('booking');
        $this->saveSettingsGroup('auth');
    }

    /**
     * Save booking wizard settings.
     */
    public function saveBookingWizardSettings(): void
    {
        $this->saveSettingsGroup('booking_wizard');
    }

    /**
     * Save map settings.
     */
    public function saveMapSettings(): void
    {
        $this->saveSettingsGroup('map');
    }

    /**
     * Save contact settings.
     */
    public function saveContactSettings(): void
    {
        $this->saveSettingsGroup('contact');
    }

    /**
     * Save appearance settings.
     */
    public function saveAppearanceSettings(): void
    {
        // Before saveSettingsGroup() stores any pending upload: a bad logo must not leave the other one stored.
        $this->assertLogoUploadsAcceptable();
        $this->saveSettingsGroup('appearance');
    }

    /**
     * Save marketing settings.
     */
    public function saveMarketingSettings(): void
    {
        $this->saveSettingsGroup('marketing');
    }

    /**
     * Save email settings.
     */
    public function saveEmailSettings(): void
    {
        $this->saveSettingsGroup('email');

        if (isset($this->data['email'])) {
            $this->data['email']['smtp_password'] = null;
        }
    }

    /**
     * Save SMS settings.
     */
    public function saveSmsSettings(): void
    {
        $this->saveSettingsGroup('sms');
    }

    /**
     * Save CMS settings.
     */
    public function saveCmsSettings(): void
    {
        $this->saveSettingsGroup('cms');
    }

    /**
     * Save integrations settings.
     */
    public function saveIntegrationsSettings(): void
    {
        $this->saveSettingsGroup('integrations');
    }

    /**
     * Checkout settings tab.
     */
    private function checkoutTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Checkout')
            ->id('checkout')
            ->key('checkout')
            ->icon('heroicon-o-clipboard-document-list')
            ->schema([
                Section::make('Treści zgód')
                    ->description('Teksty wyświetlane przy checkboxach zgód w formularzu zamówienia. Używaj edytora aby osadzić linki bezpośrednio w treści zgody (zaznacz słowo → kliknij ikonę linku). Możesz użyć {org_name} w treści zgody RODO jako zmiennej dla nazwy Twojej firmy.')
                    ->schema([
                        RichEditor::make('checkout.terms_label')
                            ->label('Tekst zgody na Regulamin')
                            ->toolbarButtons(['bold', 'italic', 'link'])
                            ->disableToolbarButtons(['attachFiles'])
                            ->extraInputAttributes(['style' => 'min-height: 7rem;'])
                            ->helperText('Treść checkboxa "Akceptuję Regulamin". Zaznacz słowo i kliknij ikonę linku aby wstawić link do regulaminu bezpośrednio w tekście. Puste pole oznacza treść domyślną.')
                            ->columnSpanFull(),

                        RichEditor::make('checkout.rodo_label')
                            ->label('Tekst zgody RODO')
                            ->toolbarButtons(['bold', 'italic', 'link'])
                            ->disableToolbarButtons(['attachFiles'])
                            ->extraInputAttributes(['style' => 'min-height: 7rem;'])
                            ->helperText('Treść zgody na przetwarzanie danych osobowych (Art. 13 RODO). Użyj {org_name} jako zmiennej dla nazwy Twojej firmy. Możesz wstawić link do polityki prywatności bezpośrednio w tekście. Puste pole oznacza treść domyślną.')
                            ->columnSpanFull(),

                        RichEditor::make('checkout.withdrawal_label')
                            ->label('Tekst wyłączenia prawa odstąpienia')
                            ->toolbarButtons(['bold', 'italic', 'link'])
                            ->disableToolbarButtons(['attachFiles'])
                            ->extraInputAttributes(['style' => 'min-height: 7rem;'])
                            ->helperText('Informacja o braku prawa odstąpienia od umowy (Art. 38(1)(12) UoPK). Nie zmieniaj bez konsultacji prawnej. Puste pole oznacza treść domyślną.')
                            ->columnSpanFull(),

                        RichEditor::make('checkout.deposit_policy_note')
                            ->label('Notatka o kaucji')
                            ->toolbarButtons(['bold', 'italic', 'link'])
                            ->disableToolbarButtons(['attachFiles'])
                            ->extraInputAttributes(['style' => 'min-height: 7rem;'])
                            ->helperText('Opcjonalny tekst wyjaśniający zasady kaucji. Wyświetlany tylko gdy zamówienie wymaga kaucji.')
                            ->columnSpanFull(),
                    ]),

                Section::make('Zapytania klientów')
                    ->description('Pytania wysyłane przez klientów ze strony produktu. Zobaczysz je w zakładce „Zapytania”.')
                    ->schema([
                        TextInput::make('checkout.inquiry_email')
                            ->label('E-mail dla zapytań')
                            ->email()
                            ->placeholder('kontakt@twoja-wypozyczalnia.pl')
                            ->helperText('Na ten adres przychodzi wiadomość o nowym zapytaniu. Gdy pole jest puste, używany jest adres nadawcy z ustawień e-mail.'),

                        TextInput::make('checkout.inquiry_retention_months')
                            ->label('Usuwaj zamknięte zapytania po (miesiące)')
                            ->numeric()
                            ->minValue((int) config('retention.inquiry_months_min'))
                            ->maxValue((int) config('retention.inquiry_months_max'))
                            ->helperText('Liczone od zamknięcia zapytania. Zapytania, które nie są zamknięte, zostają.')
                            // ->default() does not apply to a settings form that is already filled.
                            ->afterStateHydrated(function (TextInput $component, mixed $state): void {
                                if (blank($state)) {
                                    $component->state((int) config('retention.inquiry_months'));
                                }
                            }),
                    ]),

                Section::make('Sposoby rozliczenia')
                    ->description('Jak klient może opłacić zamówienie. Jeśli włączysz oba, klient wybiera przy checkoucie.')
                    ->schema([
                        Toggle::make('checkout.settlement_online_enabled')
                            ->label('Płatność online (Przelewy24)')
                            ->helperText('Standardowa płatność kartą/BLIK/przelewem przez Przelewy24, od razu przy zamówieniu.'),

                        Toggle::make('checkout.settlement_offline_enabled')
                            ->label('Płatność przy odbiorze (gotówka / przelew)')
                            ->helperText('Klient rezerwuje sprzęt bez płatności online — Ty potwierdzasz zamówienie w panelu, a wpłatę odnotowujesz przy odbiorze.')
                            ->live(),

                        TextInput::make('checkout.offline_reservation_hold_hours')
                            ->label('Czas na potwierdzenie zamówienia z płatnością przy odbiorze (godziny)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(168)
                            ->helperText('Tyle godzin masz na potwierdzenie zamówienia z płatnością przy odbiorze, ale najpóźniej do 20:00 w dniu przed odbiorem. Wyjątek: zamówienie na dziś albo złożone po 18:00 na jutro potwierdzasz do zamknięcia oddziału w dniu odbioru (gdy nie ma wpisanych godzin albo oddział jest wtedy zamknięty: do 18:00). Zawsze masz co najmniej 2 godziny. Do tego czasu sprzęt jest zablokowany, a niepotwierdzone zamówienie anuluje się samo. Potwierdzone nie wygasa. Zakres: 1–168 h (7 dni). Puste pole oznacza 48 godzin.')
                            ->visible(fn (Get $get): bool => (bool) $get('checkout.settlement_offline_enabled')),
                    ]),

                Section::make('Dane osobowe')
                    ->description('Zakres danych zbieranych od klienta indywidualnego przy zamówieniu.')
                    ->schema([
                        Toggle::make('checkout.pesel_required')
                            ->label('Wymagaj numeru PESEL')
                            ->helperText('Domyślnie wyłączone (minimalizacja danych — zgodnie z RODO). Numer PESEL nie jest używany do niczego w systemie — nie trafia na protokół wydania/zwrotu. Jeśli mimo to potrzebujesz go zbierać, klient go poda; podany numer jest zawsze weryfikowany sumą kontrolną, niezależnie od tego ustawienia.')
                            ->default(false),
                    ]),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveCheckout')
                        ->label('Zapisz ustawienia checkout')
                        ->action('saveCheckoutSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Save checkout settings.
     */
    public function saveCheckoutSettings(): void
    {
        $this->saveSettingsGroup('checkout');
    }

    /**
     * Rentals settings tab.
     */
    private function rentalsTab(): Tabs\Tab
    {
        return Tabs\Tab::make('Wypożyczalnia')
            ->id('wypozyczalnia')
            ->key('wypozyczalnia')
            ->icon('heroicon-o-arrow-path-rounded-square')
            ->schema([
                Section::make('Przedłużenie wypożyczenia')
                    ->description('Pozwól klientom składać wnioski o przedłużenie aktywnych wypożyczeń. Każdy wniosek wymaga Twojego zatwierdzenia.')
                    ->schema([
                        Toggle::make('rentals.rental_extension_enabled')
                            ->label('Zezwól na wnioski o przedłużenie')
                            ->helperText('Gdy włączone, klienci zobaczą formularz przedłużenia w szczegółach zamówienia. Wyłącz, jeśli Twój kalendarz jest zbyt pełny na przyjmowanie dodatkowych wniosków.')
                            ->default(false),
                    ]),

                \Filament\Schemas\Components\Actions::make([
                    \Filament\Actions\Action::make('saveRentals')
                        ->label('Zapisz ustawienia')
                        ->action('saveRentalsSettings')
                        ->color('primary')
                        ->icon('heroicon-o-check'),
                ])->columnSpanFull(),
            ]);
    }

    /**
     * Save rentals settings.
     */
    public function saveRentalsSettings(): void
    {
        $this->saveSettingsGroup('rentals');
    }

    /**
     * Test email connection.
     */
    public function testEmailConnection(): void
    {
        if (! $this->isTabVisible('email')) {
            $this->refuseUnavailableSettings();

            return;
        }

        try {
            $user = auth()->user();

            if (! $user || ! $user->email) {
                Notification::make()
                    ->title('No user email found')
                    ->danger()
                    ->send();

                return;
            }

            // Send test email
            Mail::raw('This is a test email from Registro system settings.', function ($message) use ($user) {
                $message->to($user->email)
                    ->subject('Test Email - Registro');
            });

            Notification::make()
                ->title('Test email sent successfully')
                ->body("Check your inbox at {$user->email}")
                ->success()
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Email test failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Test SMS connection.
     */
    public function testSmsConnection(): void
    {
        if (! $this->isTabVisible('sms')) {
            $this->refuseUnavailableSettings();

            return;
        }

        try {
            $user = auth()->user();

            if (! $user || ! $user->phone_e164) {
                Notification::make()
                    ->title('No phone number found')
                    ->body('Your user account does not have a phone number (phone_e164). Please add one to test SMS.')
                    ->danger()
                    ->send();

                return;
            }

            // Get SMS service
            $smsService = app(SmsService::class);

            // Send test SMS
            $result = $smsService->sendTestSms(
                $user->phone_e164,
                app()->getLocale()
            );

            Notification::make()
                ->title('Test SMS sent successfully')
                ->body("Check your phone at {$user->phone_e164}")
                ->success()
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('SMS test failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Get form actions.
     *
     * Note: Tab-specific actions (like test buttons) are defined within their
     * respective tab methods (emailTab, smsTab) to keep them contextual.
     * This method returns empty to avoid global actions appearing on all tabs.
     */
    protected function getFormActions(): array
    {
        return [];
    }

    /**
     * Account closure tab — informational + closure request action.
     *
     * Core tab (not in TAB_MODULE_MAP) — always visible to all admins.
     * Closure does NOT happen automatically: the action only flags the org and
     * mails the platform operator (global `account.closure_request_email`). The operator
     * then runs the guarded offboarding. There is NO super-admin on a dedicated tenant
     * stack, so the recipient is an address, never a role.
     */
    /**
     * Resolve the current tenant's Organization once per request (memoised).
     * Avoids the N+1 of re-querying in each closure-tab closure on every render.
     */
    private function closureOrg(): ?Organization
    {
        if (! $this->closureOrgResolved) {
            $tenant = TenantFeature::currentTenant();
            $this->closureOrgCache = $tenant ? Organization::find($tenant->id) : null;
            $this->closureOrgResolved = true;
        }

        return $this->closureOrgCache;
    }

    private function accountClosureTab(): Tabs\Tab
    {
        $closureEmail = app(SettingsManager::class)->closureRequestEmail();

        return Tabs\Tab::make('Konto')
            ->id('konto')
            ->key('konto')
            ->icon('heroicon-o-shield-exclamation')
            ->schema([
                Section::make('Zamknięcie konta')
                    ->description('Procedura zamknięcia organizacji na platformie Registro')
                    ->schema([
                        // Status placeholder — visible only when there is something to report.
                        Placeholder::make('closure_status')
                            ->label('Status')
                            ->content(function (): HtmlString|string {
                                $org = $this->closureOrg();
                                if ($org === null) {
                                    return '';
                                }

                                if ($org->lifecycle_state === OrganizationLifecycleState::Closed) {
                                    return new HtmlString(
                                        '<span class="font-semibold text-red-600">Konto zamknięte.</span>'
                                    );
                                }

                                if ($org->lifecycle_state === OrganizationLifecycleState::Closing) {
                                    return new HtmlString(
                                        '<span class="font-semibold text-orange-600">W trakcie zamknięcia — konto jest w procesie zamknięcia.</span>'
                                    );
                                }

                                if ($org->closure_requested_at !== null) {
                                    $date = $org->closure_requested_at->format('d.m.Y');

                                    return new HtmlString(
                                        "<span class=\"font-semibold text-yellow-600\">Wniosek o zamknięcie konta złożony dnia {$date} — oczekuje na rozpatrzenie.</span>"
                                    );
                                }

                                return '';
                            })
                            ->visible(function (): bool {
                                $org = $this->closureOrg();
                                if ($org === null) {
                                    return false;
                                }

                                return in_array($org->lifecycle_state, [
                                    OrganizationLifecycleState::Closing,
                                    OrganizationLifecycleState::Closed,
                                ], true) || $org->closure_requested_at !== null;
                            }),

                        // Info placeholder — visible only when no request is pending and state allows.
                        Placeholder::make('closure_info')
                            ->label('Jak złożyć wniosek?')
                            ->content(
                                'Zamknięcie konta odbywa się na wniosek — po jego złożeniu administrator platformy '
                                ."skontaktuje się z Tobą pod adresem {$closureEmail}. "
                                .'Przed złożeniem wniosku upewnij się, że wszystkie aktywne zamówienia, wizyty '
                                .'i wypożyczenia zostały zakończone lub anulowane. '
                                .'Przed zamknięciem konta otrzymasz eksport swoich danych.'
                            )
                            ->visible(function (): bool {
                                $org = $this->closureOrg();
                                if ($org === null) {
                                    return true;
                                }

                                return ! in_array($org->lifecycle_state, [
                                    OrganizationLifecycleState::Closing,
                                    OrganizationLifecycleState::Closed,
                                ], true) && $org->closure_requested_at === null;
                            }),

                        // Request button — hidden once a request is pending or the org is closing/closed.
                        \Filament\Schemas\Components\Actions::make([
                            \Filament\Actions\Action::make('requestClosure')
                                ->label('Złóż wniosek o zamknięcie')
                                ->color('danger')
                                ->icon('heroicon-o-x-circle')
                                ->authorize(fn () => auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false)
                                ->requiresConfirmation()
                                ->modalHeading('Potwierdź wniosek o zamknięcie konta')
                                ->modalDescription(
                                    'Złożenie wniosku powiadomi administrację platformy Registro. '
                                    .'Twoje konto NIE zostanie zamknięte automatycznie — '
                                    .'administrator skontaktuje się z Tobą. Czy chcesz kontynuować?'
                                )
                                ->modalSubmitActionLabel('Tak, złóż wniosek')
                                // A closure, not the string form: with a string, Filament's wire:click calls the method
                                // directly and the confirmation modal above never opens.
                                ->action(fn () => $this->requestClosure()),
                        ])
                            ->key('request_closure_actions')
                            ->columnSpanFull()
                            ->hidden(function (): bool {
                                $org = $this->closureOrg();
                                if ($org === null) {
                                    return false;
                                }

                                return in_array($org->lifecycle_state, [
                                    OrganizationLifecycleState::Closing,
                                    OrganizationLifecycleState::Closed,
                                ], true) || $org->closure_requested_at !== null;
                            }),

                        // Withdraw button: the only place the flag is cleared on a dedicated stack
                        // (no /platform "Odrzuć wniosek" there). Not offered once closing has started.
                        \Filament\Schemas\Components\Actions::make([
                            \Filament\Actions\Action::make('withdrawClosureRequest')
                                ->label(__('account_closure.withdraw.label'))
                                ->color('gray')
                                ->icon('heroicon-o-arrow-uturn-left')
                                ->authorize(fn () => auth()->user()?->hasAnyRole(['admin', 'super-admin']) ?? false)
                                ->requiresConfirmation()
                                ->modalHeading(__('account_closure.withdraw.modal_heading'))
                                ->modalDescription(__('account_closure.withdraw.modal_description'))
                                ->modalSubmitActionLabel(__('account_closure.withdraw.submit'))
                                // A closure, not the string form: with a string, Filament's wire:click calls the method
                                // directly and the confirmation modal above never opens.
                                ->action(fn () => $this->withdrawClosureRequest()),
                        ])
                            ->key('withdraw_closure_actions')
                            ->columnSpanFull()
                            ->visible(function (): bool {
                                $org = $this->closureOrg();
                                if ($org === null || $org->closure_requested_at === null) {
                                    return false;
                                }

                                return ! in_array($org->lifecycle_state, [
                                    OrganizationLifecycleState::Closing,
                                    OrganizationLifecycleState::Closed,
                                ], true);
                            }),
                    ]),
            ]);
    }

    /**
     * The mailbox that receives closure requests: the platform-GLOBAL setting, not a role.
     * Null when it is missing or not an address; the caller must NOT pretend it sent anything.
     */
    private function closureRecipient(): ?string
    {
        $raw = app(SettingsManager::class)->getGlobal('account.closure_request_email');
        $email = is_string($raw) ? trim($raw) : '';

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /**
     * Process a tenant's closure request.
     *
     * Flags the org with closure_requested_at, writes a durable audit log entry,
     * and mails the operator address. Does NOT change lifecycle_state; the operator
     * runs the guarded offboarding separately.
     */
    public function requestClosure(): void
    {
        $org = TenantFeature::currentTenant();

        if ($org === null) {
            Notification::make()
                ->title('Brak kontekstu organizacji')
                ->warning()
                ->send();

            return;
        }

        if (in_array($org->lifecycle_state, [
            OrganizationLifecycleState::Closing,
            OrganizationLifecycleState::Closed,
        ], true)) {
            Notification::make()
                ->title('Konto jest już w trakcie zamykania')
                ->body('Twoje konto jest już w trakcie procesu zamknięcia. Skontaktuj się z administratorem.')
                ->info()
                ->send();

            return;
        }

        // Resolve the recipient BEFORE touching the flag. With no one to tell, flagging the org
        // would show "pending" in the UI, hide the request button and leave the operator
        // uninformed: a request that exists only on the client's screen. Fail loudly instead.
        $recipient = $this->closureRecipient();

        if ($recipient === null) {
            Log::error('Account closure request could not be delivered: account.closure_request_email is missing or invalid.', [
                'organization_id' => $org->id,
                'user_id' => auth()->id(),
            ]);

            Notification::make()
                ->title(__('account_closure.no_recipient.title'))
                ->body(__('account_closure.no_recipient.body'))
                ->danger()
                ->send();

            return;
        }

        // Flag + lifecycle log + mail are ONE unit: if handing the mail to the queue throws (Redis
        // down, bad mail config) the transaction rolls the flag and the log row back, so the UI never
        // shows a "pending" request the operator was not told about. Deliberately NOT
        // ShouldQueueAfterCommit here: that would move the dispatch outside the transaction, where a
        // failure could no longer undo the flag. (A mail job that fails LATER, in the worker, is
        // invisible to the UI; it lands in failed_jobs.)
        //
        // The UPDATE itself is the atomic gate: it flips a null timestamp only for a non-closing org,
        // so two concurrent Livewire requests (TOCTOU) or a state change after the pre-check above
        // cannot double-fire or file a request for an org that is already being closed.
        try {
            $filed = \Illuminate\Support\Facades\DB::transaction(function () use ($org, $recipient): bool {
                $affected = \Illuminate\Support\Facades\DB::table('organizations')
                    ->where('id', $org->id)
                    ->whereNull('closure_requested_at')
                    ->whereNotIn('lifecycle_state', self::CLOSURE_BLOCKING_STATES)
                    ->update(['closure_requested_at' => now()]);

                if ($affected === 0) {
                    return false;
                }

                $org->refresh();

                OrganizationLifecycleLog::record($org, 'closure_requested', auth()->user());

                NotificationFacade::route('mail', $recipient)
                    ->notify(new OrganizationClosureRequestedNotification($org, auth()->user()));

                return true;
            });
        } catch (\Throwable $e) {
            Log::error('Account closure request failed and was rolled back.', [
                'organization_id' => $org->id,
                'user_id' => auth()->id(),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            Notification::make()
                ->title(__('account_closure.send_failed.title'))
                ->body(__('account_closure.send_failed.body'))
                ->danger()
                ->send();

            return;
        }

        if (! $filed) {
            $org->refresh();

            if (in_array($org->lifecycle_state, [OrganizationLifecycleState::Closing, OrganizationLifecycleState::Closed], true)) {
                Notification::make()
                    ->title('Konto jest już w trakcie zamykania')
                    ->body('Twoje konto jest już w trakcie procesu zamknięcia. Skontaktuj się z administratorem.')
                    ->info()
                    ->send();

                return;
            }

            Notification::make()
                ->title('Wniosek już złożony')
                ->body('Wniosek o zamknięcie konta został już złożony dnia '.$org->closure_requested_at?->format('d.m.Y').'.')
                ->info()
                ->send();

            return;
        }

        Notification::make()
            ->title('Wniosek wysłany')
            ->body('Wniosek o zamknięcie konta został złożony. Skontaktujemy się z Tobą wkrótce.')
            ->success()
            ->send();
    }

    /**
     * Withdraw a pending closure request (clears `closure_requested_at`).
     *
     * On a dedicated tenant stack this is the only way to clear the flag: the
     * platform panel's "Odrzuć wniosek" does not exist there. Does not touch
     * lifecycle_state, and is refused once closing has started (Reaktywuj is the operator's).
     */
    public function withdrawClosureRequest(): void
    {
        $org = TenantFeature::currentTenant();

        if ($org === null) {
            Notification::make()
                ->title('Brak kontekstu organizacji')
                ->warning()
                ->send();

            return;
        }

        if (in_array($org->lifecycle_state, [
            OrganizationLifecycleState::Closing,
            OrganizationLifecycleState::Closed,
        ], true)) {
            Notification::make()
                ->title(__('account_closure.withdraw.too_late'))
                ->info()
                ->send();

            return;
        }

        // Atomic, same reasoning as the request: only the call that flips non-null -> null logs, and
        // the state guard sits in the UPDATE itself (0 rows = refused), not only in the check above.
        $withdrawn = \Illuminate\Support\Facades\DB::transaction(function () use ($org): bool {
            $affected = \Illuminate\Support\Facades\DB::table('organizations')
                ->where('id', $org->id)
                ->whereNotNull('closure_requested_at')
                ->whereNotIn('lifecycle_state', self::CLOSURE_BLOCKING_STATES)
                ->update(['closure_requested_at' => null]);

            if ($affected === 0) {
                return false;
            }

            OrganizationLifecycleLog::record($org->refresh(), 'closure_request_withdrawn', auth()->user());

            return true;
        });

        if (! $withdrawn) {
            $org->refresh();
            $closing = in_array($org->lifecycle_state, [OrganizationLifecycleState::Closing, OrganizationLifecycleState::Closed], true);

            Notification::make()
                ->title($closing ? __('account_closure.withdraw.too_late') : __('account_closure.withdraw.nothing_pending'))
                ->info()
                ->send();

            return;
        }

        // The tenant's right to withdraw does not depend on the operator's mailbox: the mail is
        // best-effort, but a failure is logged and shown, never silent.
        if (! $this->notifyOperatorOfWithdrawal($org)) {
            Notification::make()
                ->title(__('account_closure.withdraw.done_title'))
                ->body(__('account_closure.withdraw.done_operator_not_told'))
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('account_closure.withdraw.done_title'))
            ->body(__('account_closure.withdraw.done_body'))
            ->success()
            ->send();
    }

    /**
     * Tell the operator (same global address as the request) that the request was taken back.
     * Returns false, after logging, when there is no usable address or the dispatch throws.
     */
    private function notifyOperatorOfWithdrawal(Organization $org): bool
    {
        $recipient = $this->closureRecipient();

        if ($recipient === null) {
            Log::error('Account closure withdrawal could not be announced: account.closure_request_email is missing or invalid.', [
                'organization_id' => $org->id,
                'user_id' => auth()->id(),
            ]);

            return false;
        }

        try {
            NotificationFacade::route('mail', $recipient)
                ->notify(new OrganizationClosureWithdrawnNotification($org, auth()->user()));
        } catch (\Throwable $e) {
            Log::error('Account closure withdrawal mail could not be dispatched.', [
                'organization_id' => $org->id,
                'user_id' => auth()->id(),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Heroicon outline icons for selection.
     *
     * @return array<string, string> Icon name => Human-readable label
     */
    protected static function getHeroiconOptions(): array
    {
        return Heroicons::options('o');
    }
}
