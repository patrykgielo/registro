<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The icon names of the blade-heroicons package: one list for every icon picker of the panel, and a safe
 * component name for the pages that print a stored one.
 *
 * Only the LEADING style prefix is stripped from a file name. Removing every occurrence turned
 * "s-arrows-pointing-in" into "arrowpointing-in", a name no view can render (ViewException, HTTP 500).
 */
final class Heroicons
{
    public const FALLBACK = 'archive-box';

    private const SVG_DIR = 'vendor/blade-ui-kit/blade-heroicons/resources/svg';

    /**
     * @param  's'|'o'|'m'  $style
     * @return list<string>
     */
    public static function names(string $style): array
    {
        $files = glob(base_path(self::SVG_DIR)."/{$style}-*.svg") ?: [];

        return array_map(fn (string $file): string => substr(basename($file, '.svg'), strlen($style) + 1), $files);
    }

    /**
     * @param  's'|'o'|'m'  $style
     * @return array<string, string> name => label, sorted by label
     */
    public static function options(string $style): array
    {
        $options = [];

        foreach (self::names($style) as $name) {
            $options[$name] = ucwords(str_replace('-', ' ', $name));
        }

        asort($options);

        return $options;
    }

    /**
     * "heroicon-{style}-{name}" of an existing icon. A name mangled by the old picker (the solid or the
     * outline list, whatever style the page draws) is shown as the icon it meant; empty or unknown names
     * give the fallback.
     */
    public static function component(?string $name, string $style = 'o'): string
    {
        if ($name !== null && ! self::exists($name, $style)) {
            $name = self::repair(self::repair($name, 's'), 'o');
        }

        return "heroicon-{$style}-".(self::exists($name, $style) ? $name : self::FALLBACK);
    }

    /**
     * Stored name for a picker: a name mangled by the old option list becomes the real one. Anything else is
     * returned as it is, so the field's own validation still reports an unknown value instead of losing it.
     */
    public static function repair(mixed $name, string $style): mixed
    {
        if (! is_string($name) || self::exists($name, $style)) {
            return $name;
        }

        foreach (self::names($style) as $real) {
            if (str_replace("{$style}-", '', "{$style}-{$real}") === $name) {
                return $real;
            }
        }

        return $name;
    }

    private static function exists(?string $name, string $style): bool
    {
        // The pattern keeps a stored value from walking out of the icon directory.
        return $name !== null
            && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $name) === 1
            && is_file(base_path(self::SVG_DIR)."/{$style}-{$name}.svg");
    }
}
