<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A value reaches a script in a view only through @js() / Js::from().
 *
 * {{ }} escapes for HTML. In an attribute that a script reads (x-data, x-show, @click, :class, onclick, wire:click …)
 * the browser turns &#039; back into an apostrophe BEFORE the script runs, so '{{ $name }}' ends early at "O'Brien" and
 * the rest of the value is read as code. In a <script> block the entity stays, so the script gets a different text.
 *
 * Numbers, ids, route() and fixed words are recognised below. Anything else has to be listed with its reason.
 *
 * Not seen here: attributes built in PHP, unquoted attributes, <?= ?>, @lang, javascript: addresses, style, and scripts
 * that put text into the page themselves (innerHTML).
 */
class ViewScriptDataTest extends TestCase
{
    /**
     * Expressions that cannot carry text typed by a person.
     */
    private const SAFE = [
        '/^\((int|float|bool)\)\s*[^.?]+$/',
        '/^\$\w+(\?->|->)id(\s*\?\?\s*\'null\')?$/',
        '/^(count|md5)\([^().]*(\([^().]*\))?[^().]*\)$/',
        '/^csrf_token\(\)$/',
        '/^route\((?:[^()]|\([^()]*\))*\)$/',
        // Whatever the condition is, only one of two fixed words is printed
        '/^[^?]*(?:\?\?[^?]*)?\?\s*\'[\w\s-]*\'\s*:\s*\'[\w\s-]*\'$/',
    ];

    /**
     * Checked by hand: where each value comes from. None of them holds text typed by a person.
     */
    private const LISTED = [
        // The step number and key BookingController::shareWizardData() passes, a form id written in the step's view
        'booking-wizard/layout.blade.php' => ['$currentStep ?? 1', '$currentStepKey ?? "service"', '$formId ?? \'booking-form\'', 'config(\'session.lifetime\', 120)'],
        // Installation settings
        'booking-wizard/steps/vehicle-location.blade.php' => ['$googleMapsApiKey', '$googleMapsMapId'],
        'profile/pages/address.blade.php' => ['$googleMapsApiKey'],
        // Written in the view that uses the component
        'components/booking-wizard/bottom-sheet.blade.php' => ['$id', '$maxWidth'],
        'components/booking-wizard/calendar.blade.php' => ['$minDate'],
        'components/inquiry/form.blade.php' => ['$date'],
        'components/interactive/tabs.blade.php' => ['$active', '$index'],
        'components/ios/input.blade.php' => ['$inputId'],
        // Matched against GTM-[A-Z0-9]{6,8} a few lines above
        'components/gtm-head.blade.php' => ['$gtmId'],
        // MaintenanceType::retryAfter()
        'errors/maintenance-deployment.blade.php' => ['$retry_after * 1000'],
        // uniqid(), numeric columns
        'filament/components/google-maps-picker.blade.php' => ['$googleMapsApiKey', '$latitude', '$longitude', '$mapId', '$radiusKm'],
        'filament/components/location-map-picker.blade.php' => ['$googleMapsApiKey', '$latitude', '$longitude', '$mapId'],
        // The id Filament gives the field; the day's number, "from" / "to"
        'filament/forms/components/opening-exceptions.blade.php' => ['$id'],
        'filament/forms/components/opening-week.blade.php' => ['$end', '$index'],
        // periodOptions(): fixed list
        // On <x-slot> Blade leaves @js() as text: no value is printed, and the two filter chips do not work (own ticket)
        'filament/pages/analytics-overview.blade.php' => ['$option[\'value\']', '@js($remainingDevices)', '@js($remainingUtm)'],
        'filament/pages/statistics.blade.php' => ['$option[\'value\']'],
        'filament/platform/pages/statistics.blade.php' => ['$option[\'value\']'],
        // MaintenanceService::generateSecretToken()
        'filament/pages/maintenance-settings.blade.php' => ['$secretToken'],
        // Js::from() at the top of the view
        'filament/pages/menu-editor-row.blade.php' => ['$keyArgument', '$keyArguments'],
        // Our own translation
        'profile/partials/tab-address.blade.php' => ['__("Czy na pewno chcesz usunąć ten adres?")'],
        'profile/partials/tab-vehicle.blade.php' => ['__("Czy na pewno chcesz usunąć ten pojazd?")'],
        // Numbers, today's date, route()
        'services/show.blade.php' => [
            '$calApiUrl', '$calendarId', '$curMonth', '$curYear', '$dayRate', '$deposit', '$longRate', '$todayStr', '$weekRate',
            '(int) ($service->price_threshold_days ?? 0)',
            '$selectedLocationId !== null ? (int) $selectedLocationId : \'null\'',
            '$service->price_on_request ? 0 : (float) ($service->price ?? $service->price_per_day ?? 0)',
        ],
    ];

    public function test_views_hand_values_to_scripts_only_through_js(): void
    {
        $root = dirname(__DIR__, 2).'/resources/views';
        $found = [];
        $used = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

            if (! str_ends_with($path, '.blade.php') || str_starts_with($path, 'vendor/')) {
                continue;
            }

            foreach (self::rawValuesInScripts((string) file_get_contents($file->getPathname())) as [$line, $expression]) {
                if (in_array($expression, self::LISTED[$path] ?? [], true)) {
                    $used[$path][$expression] = $expression;

                    continue;
                }

                $found[] = "{$path}:{$line}  {$expression}";
            }
        }

        sort($found);

        $this->assertSame([], $found, 'Hand the value over with @js(...) instead of {{ }}.');

        foreach (self::LISTED as $path => $expressions) {
            $this->assertSame([], array_values(array_diff($expressions, $used[$path] ?? [])), "No longer in {$path}: remove it from LISTED.");
        }
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function views(): array
    {
        return [
            'text in x-data' => ["<div x-data=\"{ name: '{{ \$name }}' }\">", ['$name']],
            'over several lines' => ["<form\n x-data=\"{\n  a: 1,\n  name: '{{ old('name', \$p['name'] ?? '') }}',\n }\">", ["old('name', \$p['name'] ?? '')"]],
            'double quotes in the expression' => ['<div x-show="a === \'{{ $row["name"] }}\'">', ['$row["name"]']],
            'event, binding and native handler' => ["<a @click=\"go('{{ \$a }}')\" :class=\"'{{ \$b }}'\" onclick=\"go('{{ \$c }}')\" wire:click=\"go('{{ \$d }}')\">", ['$a', '$b', '$c', '$d']],
            'unescaped output' => ["<div x-init=\"go('{!! \$name !!}')\">", ['$name']],
            'script block' => ["<script>const a = '{{ \$name }}';</script>", ['$name']],
            'joined onto a safe start' => ['<div x-data="{ a: \'{{ (int) $id.$name }}\', b: \'{{ $ok ? \'yes\' : $name }}\' }">', ['(int) $id.$name', '$ok ? \'yes\' : $name']],
            'js helper' => ["<div x-data=\"{ name: @js(\$p['name'] ?? '\"') }\" @click=\"go({{ Js::from(\$a) }})\"><script>go(@js(\$b))</script>", []],
            'js helper joined onto more text' => ['<div x-data="{ a: {{ Js::from($a).$name }}, b: {{ md5($a) ?: trim($name) }} }">', ['Js::from($a).$name', 'md5($a) ?: trim($name)']],
            'js helper between single quotes' => ["<div x-data='{ a: @js(\$a), b: {{ Js::from(\$b) }}, c: @json(\$c) }'>", ['@js($a)', 'Js::from($b)']],
            'json between double quotes' => ['<div x-data="{ a: @json($a) }"><script>b(@json($b))</script>', ['@json($a)']],
            'js helper on a component' => ['<x-ui.button @click="go(@js($a))" x-on:click="go({{ Js::from($b) }})">', ['@js($a)']],
            'escaped prefix on a component' => ["<x-ui.button ::class=\"'{{ \$a }}'\" @@click=\"go('{{ \$b }}')\">", ['$a', '$b']],
            'ids, numbers, routes, fixed words' => ["<div x-data=\"{ id: {{ \$item->id }}, n: {{ (int) \$n }}, on: {{ old('x') ? 'true' : 'false' }}, url: '{{ route('a', [\$b]) }}' }\">", []],
            'plain attributes and text' => ["<input value=\"{{ \$name }}\" title='{{ \$name }}' wire:key=\"{{ \$name }}\">{{ \$name }}", []],
            'blade comment' => ["{{-- <div x-data=\"'{{ \$name }}'\"> --}}", []],
            'address of a script' => ['<script src="https://x.test/?key={{ $key }}"></script>', []],
            'structured data' => ['<script type="application/ld+json">{!! $schema !!}</script>', []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('views')]
    public function test_the_scan_sees_the_pattern(string $view, array $expected): void
    {
        $this->assertSame($expected, array_column(self::rawValuesInScripts($view), 1));
    }

    /**
     * @return list<array{0: int, 1: string}> line and expression of every value printed into a script
     */
    private static function rawValuesInScripts(string $view): array
    {
        $blank = static fn (array $match): string => str_repeat("\n", substr_count($match[0], "\n"));
        $view = (string) preg_replace_callback('/\{\{--.*?--\}\}|@php\b(?!\s*\().*?@endphp/s', $blank, $view);

        // Quotes inside {{ }} and @js() would end an attribute too early for the search below
        $expressions = [];
        $view = (string) preg_replace_callback('/\{\{(.*?)\}\}|\{!!(.*?)!!\}|(@js(?:on)?(\((?:[^()]++|(?4))*\)))/s', static function (array $match) use (&$expressions, $blank): string {
            $expressions[] = trim($match[3] ?? $match[2] ?? $match[1]);

            return "\x01".(count($expressions) - 1)."\x02".$blank($match);
        }, $view);

        $attribute = '(?<![\w:.@-])(?:x-(?!transition|ref\b|teleport|sortable)[\w:.-]+|@{1,2}[a-z][\w:.-]*|:{1,2}[a-z][\w:.-]*|on[a-z]+|wire:(?!key\b|model\b|target\b|loading\b)[\w:.-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')';
        $script = '<script\b(?![^>]*ld\+json)[^>]*>(.*?)<\/script>';
        preg_match_all("/{$attribute}|{$script}/s", $view, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        $raw = [];

        foreach ($matches as $match) {
            // The last group that matched: the attribute's value or the body of the script, never the tag around it
            [$code, $start] = $match[count($match) - 1];
            $place = ['', '"', "'", 'script'][count($match) - 1];
            preg_match_all('/<([a-z][\w.:-]*)/', substr($view, 0, $match[0][1]), $tags);
            $onComponent = $place !== 'script' && str_starts_with((string) end($tags[1]), 'x-');
            preg_match_all('/\x01(\d+)\x02/', $code, $tokens, PREG_OFFSET_CAPTURE);

            foreach ($tokens[1] as [$index, $offset]) {
                $expression = $expressions[(int) $index];

                if (! self::isSafe($expression, $place, $onComponent)) {
                    $raw[] = [substr_count(substr($view, 0, $start + $offset), "\n") + 1, $expression];
                }
            }
        }

        return $raw;
    }

    /**
     * @param  string  $place  the quote around the attribute, or "script"
     */
    private static function isSafe(string $expression, string $place, bool $onComponent): bool
    {
        // Prints '…': ends an attribute in single quotes. On a component tag Blade leaves the directive as text.
        if (preg_match('/^@js\(/', $expression) === 1) {
            return $place !== "'" && ! $onComponent;
        }

        if (preg_match('/^(\\\\?Illuminate\\\\Support\\\\)?Js::from(\((?:[^()]++|(?2))*\))$/', $expression) === 1) {
            return $place !== "'";
        }

        // Prints "…": ends an attribute in double quotes
        if (str_starts_with($expression, '@json(')) {
            return $place !== '"' && ! $onComponent;
        }

        foreach (self::SAFE as $pattern) {
            if (preg_match($pattern, $expression) === 1) {
                return true;
            }
        }

        return false;
    }
}
