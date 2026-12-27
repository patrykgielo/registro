<?php

declare(strict_types=1);

namespace App\Filament\Sections;

use Illuminate\Support\Str;

/**
 * One card of the section library: a ready variant of a block type.
 *
 * `state` is laid OVER the block's own defaults, key by key - so give a whole nested group (`query`), never
 * a part of one. A new card is one entry in {@see SectionLibrary::all()} plus one picture in
 * `resources/svg/sections/`.
 */
final readonly class SectionPreset
{
    /**
     * @param  array<int, string>  $synonyms  extra words the search finds the card by
     * @param  array<string, mixed>  $state
     */
    public function __construct(
        public string $key,
        public string $type,
        public SectionGroup $group,
        public string $label,
        public string $description,
        public string $picture,
        public array $synonyms = [],
        public array $state = [],
        public bool $superAdminOnly = false,
        public ?string $requiresModule = null,
    ) {}

    /** Lower case without Polish diacritics - the form `section-library.js` compares a query with. */
    public function searchText(): string
    {
        return Str::lower(Str::ascii(implode(' ', [$this->label, $this->description, ...$this->synonyms])));
    }

    public function pictureSrc(): string
    {
        return self::pictureDataUri($this->picture);
    }

    public static function pictureDataUri(string $picture): string
    {
        /** @var array<string, string> $cache */
        static $cache = [];

        return $cache[$picture] ??= 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(resource_path("svg/sections/{$picture}.svg")));
    }
}
