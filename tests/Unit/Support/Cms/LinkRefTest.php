<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Cms;

use App\Support\Cms\LinkRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The stored pointer is untrusted JSON: only a well-formed `{type, id}` is ever a pointer.
 */
class LinkRefTest extends TestCase
{
    public function test_well_formed_pointers_are_accepted(): void
    {
        $page = LinkRef::fromMixed(['type' => 'page', 'id' => 12]);
        $this->assertSame(['type' => 'page', 'id' => 12], $page?->toArray());
        $this->assertTrue($page->isKnown());

        $catalogue = LinkRef::fromMixed(['type' => 'catalogue', 'id' => 'rentals']);
        $this->assertSame('catalogue:rentals', $catalogue?->key());

        // A digit string is how an id arrives from a Select option key.
        $this->assertSame(7, LinkRef::fromMixed(['type' => 'product', 'id' => '7'])?->id);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformed(): array
    {
        return [
            'string' => ['page:12'],
            'null' => [null],
            'list' => [['page', 12]],
            'no id' => [['type' => 'page']],
            'no type' => [['id' => 3]],
            'type not a string' => [['type' => 5, 'id' => 3]],
            'id zero' => [['type' => 'page', 'id' => 0]],
            'id negative' => [['type' => 'page', 'id' => -4]],
            'id with letters' => [['type' => 'page', 'id' => '12abc']],
            'id leading zero' => [['type' => 'page', 'id' => '012']],
            'id float' => [['type' => 'page', 'id' => 1.5]],
            'id array' => [['type' => 'page', 'id' => [1]]],
            'id bool' => [['type' => 'page', 'id' => true]],
            'id beyond int' => [['type' => 'page', 'id' => '99999999999999999999']],
            'catalogue with a number' => [['type' => 'catalogue', 'id' => 3]],
            'catalogue unknown which' => [['type' => 'catalogue', 'id' => 'posts']],
            'type with uppercase' => [['type' => 'Page', 'id' => 1]],
            'type with path chars' => [['type' => '../etc', 'id' => 1]],
            'type too long' => [['type' => str_repeat('a', 40), 'id' => 1]],
            'type with a trailing newline' => [['type' => "page\n", 'id' => 1]],
            'id with a trailing newline' => [['type' => 'page', 'id' => "12\n"]],
            'unknown type, id with a trailing newline' => [['type' => 'martian', 'id' => "abc\n"]],
        ];
    }

    #[DataProvider('malformed')]
    public function test_malformed_pointers_are_rejected(mixed $value): void
    {
        $this->assertNull(LinkRef::fromMixed($value));
    }

    public function test_an_unknown_type_is_kept_but_marked_unknown(): void
    {
        $ref = LinkRef::fromMixed(['type' => 'location', 'id' => 4]);

        $this->assertNotNull($ref);
        $this->assertFalse($ref->isKnown());
        $this->assertSame(['type' => 'location', 'id' => 4], $ref->toArray());
    }

    public function test_the_option_key_round_trips(): void
    {
        foreach ([['page', 12], ['rental_category', 3], ['catalogue', 'services']] as [$type, $id]) {
            $ref = new LinkRef($type, $id);
            $this->assertEquals($ref, LinkRef::fromKey($ref->key()));
        }
    }

    public function test_a_bad_option_key_is_null(): void
    {
        foreach ([null, '', 'page', 'page:abc', ':5', 5, ['page:1']] as $key) {
            $this->assertNull(LinkRef::fromKey($key), var_export($key, true));
        }
    }
}
