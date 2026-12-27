<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Tailwind generates CSS only for class names it can read in the source. `grid-cols-{{ $n }}` is invisible
 * to it: the class "works" only while some other view happens to spell out `grid-cols-4`, and it carries no
 * breakpoint variant, so N columns land on a phone as well. Column grids go through <x-cms.columns-grid>.
 *
 * Scans every Blade view; a violation names the file and line.
 */
class NoDynamicGridColsInViewsTest extends TestCase
{
    /** `grid-cols-` immediately followed by a Blade echo or a PHP open tag. */
    private const PATTERN = '/grid-cols-(?:\{\{|\{!!|<\?)/';

    public function test_no_view_assembles_a_grid_cols_class_dynamically(): void
    {
        $violations = [];
        $root = resource_path('views');

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            foreach ($this->violationsIn((string) file_get_contents($file->getPathname())) as $line) {
                $violations[] = "{$relative}:{$line}";
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Dynamic grid-cols-* class (Tailwind cannot see it). Use <x-cms.columns-grid>:\n".implode("\n", $violations),
        );
    }

    /** @return array<string, array{0: string, 1: list<int>}> */
    public static function sources(): array
    {
        return [
            'echo after the prefix' => ['<div class="grid grid-cols-{{ $n }} gap-4">', [1]],
            'unescaped echo' => ["<p>a</p>\n<div class=\"grid-cols-{!! \$n !!}\">", [2]],
            'php tag' => ['<div class="grid-cols-<?= $n ?>">', [1]],
            'with a breakpoint variant' => ['<div class="md:grid-cols-{{ $n }}">', [1]],
            'literal classes are fine' => ['<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4">', []],
            'echo of the whole class list is fine' => ['<div class="grid {{ $gridClass }}">', []],
        ];
    }

    /**
     * @param  list<int>  $expectedLines
     */
    #[DataProvider('sources')]
    public function test_the_detector_sees_what_it_claims_to_see(string $source, array $expectedLines): void
    {
        $this->assertSame($expectedLines, $this->violationsIn($source));
    }

    /** @return list<int> 1-based line numbers */
    private function violationsIn(string $source): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $source) ?: [] as $index => $line) {
            if (preg_match(self::PATTERN, $line) === 1) {
                $lines[] = $index + 1;
            }
        }

        return $lines;
    }
}
