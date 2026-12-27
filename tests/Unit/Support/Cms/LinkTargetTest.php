<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Cms;

use App\Support\Cms\LinkTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LinkTargetTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function safe(): array
    {
        return [
            ['/wypozyczalnia'],
            ['/o-nas?x=1#a'],
            ['https://a.pl/b'],
            ['#oferta'],
            ['mailto:a@b.pl'],
            ['tel:+48123456789'],
            ['https://zażółć.pl/'],
            ['https://example.com/zażółć'],
            ['https://my_host.pl/'],
        ];
    }

    /** @return array<string, array{0: string|null}> */
    public static function unsafe(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'obfuscated javascript' => ["java\tscript:alert(1)"],
            'data' => ['data:text/html,x'],
            'protocol relative' => ['//evil.pl'],
            'userinfo' => ['https://dobra.pl@zla.pl'],
            'bare word' => ['wypozyczalnia'],
            'null' => [null],
            'empty' => [''],
            'blank' => ['   '],
        ];
    }

    #[DataProvider('safe')]
    public function test_a_safe_value_passes_through_unchanged(string $value): void
    {
        $this->assertTrue(LinkTarget::isSafe($value));
        $this->assertSame($value, LinkTarget::href($value));
    }

    #[DataProvider('unsafe')]
    public function test_an_unsafe_or_empty_value_becomes_a_hash(?string $value): void
    {
        $this->assertFalse(LinkTarget::isSafe($value));
        $this->assertSame('#', LinkTarget::href($value));
    }

    public function test_href_trims_surrounding_whitespace(): void
    {
        $this->assertSame('/wypozyczalnia', LinkTarget::href("  /wypozyczalnia\n"));
    }
}
