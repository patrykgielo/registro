<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Cms;

use App\Support\Cms\LinkFields;
use PHPUnit\Framework\TestCase;

class LinkFieldsTest extends TestCase
{
    /**
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private function blocks(): array
    {
        return [
            ['type' => 'hero', 'data' => ['cta_buttons' => [
                ['text' => 'A', 'url' => 'https://own.host/a'],
                ['text' => 'B', 'url' => '/b', 'url_ref' => ['type' => 'page', 'id' => 4]],
            ]]],
            ['type' => 'video', 'data' => ['url' => 'https://youtube.com/x']],
            ['type' => 'cta', 'data' => ['button_url' => '/c']],
            ['type' => 'content_grid', 'data' => ['query' => ['see_all_url' => '/d', 'see_all_url_ref' => ['type' => 'promotion', 'id' => 9]]]],
            ['type' => 'content_grid', 'data' => ['query' => 'garbage']],
            ['type' => 'hero', 'data' => ['cta_buttons' => 'garbage']],
            'not a block',
            ['type' => 'hero'],
        ];
    }

    public function test_it_visits_only_the_link_fields_and_survives_garbage(): void
    {
        $visited = [];

        LinkFields::each($this->blocks(), function (array &$container, string $key, string $path) use (&$visited): void {
            $visited[$path] = $container[$key] ?? null;
        });

        $this->assertSame([
            '0.data.cta_buttons.0.url' => 'https://own.host/a',
            '0.data.cta_buttons.1.url' => '/b',
            '2.data.button_url' => '/c',
            '3.data.query.see_all_url' => '/d',
        ], $visited, 'the video url is not a link field');
    }

    public function test_the_callback_can_rewrite_a_field_in_place(): void
    {
        $result = LinkFields::each($this->blocks(), function (array &$container, string $key): void {
            if (isset($container[$key]) && str_starts_with($container[$key], 'https://own.host')) {
                $container[$key] = '/a';
            }
        });

        $this->assertSame('/a', $result[0]['data']['cta_buttons'][0]['url']);
        $this->assertSame('https://youtube.com/x', $result[1]['data']['url']);
    }

    public function test_refs_collects_only_well_formed_pointers(): void
    {
        $blocks = $this->blocks();
        $blocks[] = ['type' => 'cta', 'data' => ['button_url' => '/x', 'button_url_ref' => ['type' => 'page', 'id' => 'abc']]];

        $keys = array_map(fn ($ref) => $ref->key(), LinkFields::refs($blocks));

        $this->assertSame(['page:4', 'promotion:9'], $keys);
    }

    public function test_every_link_field_of_the_panel_is_listed_and_every_listed_field_is_in_the_panel(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4).'/app/Filament/Support/BuilderBlocks.php');

        preg_match_all("/LinkPicker::make\(\s*'([a-z_]+)'/", $source, $matches);
        $used = array_unique($matches[1]);
        sort($used);

        $listed = [];
        foreach (LinkFields::MAP as $patterns) {
            foreach ($patterns as $pattern) {
                $listed[] = last(explode('.', $pattern));
            }
        }
        $listed = array_unique($listed);
        sort($listed);

        $this->assertSame($listed, $used, 'a LinkPicker in BuilderBlocks needs an entry in LinkFields::MAP (and the other way round)');
        $this->assertStringNotContainsString("self::linkField('", $source, 'block link fields are LinkPicker, not the bare text field');
    }
}
