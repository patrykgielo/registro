<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Cms;

use App\Support\Cms\PlainText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlainTextTest extends TestCase
{
    /** @return array<string, array{0: ?string, 1: ?string}> */
    public static function htmlProvider(): array
    {
        return [
            'null' => [null, null],
            'empty paragraph' => ['<p></p>', null],
            'hard spaces only' => ['<p>&nbsp;&#160;</p>', null],
            'image only' => ['<p><img src="/a.jpg" alt="Opis"></p>', null],
            'plain text' => ['Bez formatowania', 'Bez formatowania'],
            'paragraphs' => ['<p>Pierwszy.</p><p>Drugi.</p>', 'Pierwszy. Drugi.'],
            'line break and list' => ['Raz<br>dwa<ul><li>trzy</li><li>cztery</li></ul>', 'Raz dwa trzy cztery'],
            'partly bold word and punctuation' => ['<p>Super<b>cena</b>, <strong>dziś</strong>.</p>', 'Supercena, dziś.'],
            'entities' => ['<p>Młot &amp; wiertarka &quot;Pro&quot;</p>', 'Młot & wiertarka "Pro"'],
            'less-than sign as the editor stores it' => ['<p>&lt;100 kg</p><p>Dalej</p>', '<100 kg Dalej'],
            'raw less-than sign' => ['<p><100 kg</p><p>Dalej</p>', '<100 kg Dalej'],
            'typed markup stays text' => ['<p>&lt;b&gt;tekst&lt;/b&gt;</p>', '<b>tekst</b>'],
            'image between words' => ['<p>Tekst<img src="/a.jpg">dalej</p>', 'Tekst dalej'],
            'definition list' => ['<dl><dt>Moc</dt><dd>5 kW</dd></dl>', 'Moc 5 kW'],
            'unclosed script runs to the end' => ['<p>Treść</p><script>alert(1)', 'Treść'],
            'a tag that only starts like style' => ['<style-guide>Treść</style-guide> dalej', 'Treść dalej'],
            'long run of spaces' => ['a'.str_repeat(' ', 70000).'b', 'a b'],
            'code is not text' => ['<style>p{color:red}</style><p>Treść</p><script>alert(1)</script>', 'Treść'],
        ];
    }

    #[DataProvider('htmlProvider')]
    public function test_it_reads_the_text_of_html(?string $html, ?string $expected): void
    {
        $this->assertSame($expected, PlainText::fromHtml($html));
    }

    public function test_many_unclosed_scripts_do_not_slow_it_down(): void
    {
        $start = hrtime(true);

        PlainText::fromHtml(str_repeat('<script>', 32000));

        // A few milliseconds now; the pattern without the "runs to the end" branch takes seconds here.
        $this->assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    public function test_the_limit_counts_visible_characters_only(): void
    {
        $html = '<p><strong>'.str_repeat('ą', 10).'</strong> &amp; dalej</p>';

        $this->assertSame(str_repeat('ą', 10).' &...', PlainText::fromHtml($html, 12));
        $this->assertSame(str_repeat('ą', 10).' & dalej', PlainText::fromHtml($html, 18));
    }
}
