<?php

declare(strict_types=1);

namespace Tests\Unit\Rules;

use App\Rules\SafeLinkTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SafeLinkTargetTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function validTargets(): array
    {
        return [
            'relative path' => ['/wypozyczalnia'],
            'home' => ['/'],
            'path with query and fragment' => ['/o-nas?x=1#a'],
            'https url' => ['https://a.pl/b'],
            'http url' => ['http://a.pl'],
            'uppercase scheme and host' => ['HTTPS://A.PL'],
            'anchor' => ['#oferta'],
            'mailto' => ['mailto:a@b.pl'],
            'mailto with subject' => ['mailto:a@b.pl?subject=Zapytanie%20o%20wynajem'],
            'tel with country code' => ['tel:+48123456789'],
            'tel with separators' => ['tel:61-123-45-67'],
            'surrounding whitespace is trimmed' => ['  /wypozyczalnia  '],
            'idn host' => ['https://zażółć.pl/'],
            'non-ascii path' => ['https://example.com/zażółć'],
            'underscore host' => ['https://my_host.pl/'],
            'host with port' => ['https://example.com:8443/x'],
            'ipv6 literal' => ['http://[::1]:8080/'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function invalidTargets(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'mixed case javascript' => ['JaVaScRiPt:alert(1)'],
            'leading space javascript' => [' javascript:alert(1)'],
            'tab inside scheme' => ["java\tscript:alert(1)"],
            'newline inside scheme' => ["java\nscript:alert(1)"],
            'data uri' => ['data:text/html,x'],
            'vbscript' => ['vbscript:msgbox(1)'],
            'file' => ['file:///etc/passwd'],
            'protocol relative' => ['//evil.pl'],
            'backslash protocol relative' => ['/\\evil.pl'],
            'userinfo in authority' => ['https://dobra.pl@zla.pl'],
            'no host' => ['https://'],
            'bare word' => ['wypozyczalnia'],
            'bare domain' => ['example.com'],
            'tel with space' => ['tel:12 34'],
            'ftp' => ['ftp://a.pl/file'],
            'anchor with space' => ['#a b'],
            'mailto without address' => ['mailto:'],
            'mailto with foreign header' => ['mailto:a@b.pl?bcc=x@y.pl'],
            'mailto without recipient' => ['mailto:?body=x'],
            'empty authority' => ['https:///x'],
            'zero-width char inside the scheme' => ["java\u{200B}script:alert(1)"],
            'tel with spaces between groups' => ['tel:+48 123 456 789'],
            'port out of shape' => ['https://example.com:abc/'],
            'angle bracket in host' => ['https://exa<mple.com/'],
        ];
    }

    #[DataProvider('validTargets')]
    public function test_accepts_a_safe_target(string $value): void
    {
        $this->assertSame([], $this->failures($value), "`{$value}` should be accepted");
    }

    #[DataProvider('invalidTargets')]
    public function test_rejects_an_unsafe_target(string $value): void
    {
        $this->assertNotSame([], $this->failures($value), "`{$value}` should be rejected");
    }

    public function test_rejects_a_value_over_2048_characters(): void
    {
        $this->assertSame([], $this->failures('/'.str_repeat('a', 2047)), '2048 characters is the limit and still fine');
        $this->assertCount(1, $this->failures('/'.str_repeat('a', 2048)));
    }

    public function test_empty_values_are_left_to_required(): void
    {
        $this->assertSame([], $this->failures(''));
        $this->assertSame([], $this->failures(null));
    }

    public function test_a_non_string_value_is_rejected(): void
    {
        $this->assertNotSame([], $this->failures(['https://a.pl']));
    }

    /**
     * @return array<int, string>
     */
    private function failures(mixed $value): array
    {
        $messages = [];
        (new SafeLinkTarget)->validate('url', $value, function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        return $messages;
    }
}
