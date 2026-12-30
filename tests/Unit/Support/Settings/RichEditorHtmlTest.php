<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Settings;

use App\Support\Settings\RichEditorHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checked before the editor parses anything, so the result does not depend on the libxml version. */
class RichEditorHtmlTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: mixed}> */
    public static function values(): array
    {
        return [
            'plain text' => ['Akceptuję Regulamin.', '<p>Akceptuję Regulamin.</p>'],
            'inline link' => [
                'Akceptuję <a href="/regulamin">Regulamin</a> wypożyczalni.',
                '<p>Akceptuję <a href="/regulamin">Regulamin</a> wypożyczalni.</p>',
            ],
            'ampersand and Polish letters' => ['Zażółć gęślą jaźń & {org_name}', '<p>Zażółć gęślą jaźń & {org_name}</p>'],
            'element whose name starts with p' => ['<picture></picture>tekst', '<p><picture></picture>tekst</p>'],
            'already a paragraph' => ['<p>Tekst</p>', '<p>Tekst</p>'],
            'paragraph with attributes' => ['<p style="text-align: center">Tekst</p>', '<p style="text-align: center">Tekst</p>'],
            'list' => ['<ul><li>jeden</li></ul>', '<ul><li>jeden</li></ul>'],
            'empty paragraph' => ['<p></p>', '<p></p>'],
            'empty string' => ['', ''],
            'whitespace' => ["  \n ", "  \n "],
            'null' => [null, null],
        ];
    }

    #[DataProvider('values')]
    public function test_text_without_a_block_element_is_wrapped(mixed $value, mixed $expected): void
    {
        $this->assertSame($expected, RichEditorHtml::withBlocks($value));
    }
}
