<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Pins the WCAG contrast fix for the status badge (123k99cu9u0): the status variants of x-ui.badge
 * render `bg-{color}/10 text-{color}`, where the shared --color-success/warning/error/info tokens miss
 * 4.5:1, so they use the badge-* set (see design-tokens.css).
 */
class BadgeSurfaceContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_light_surface_badge_uses_the_light_optimized_tokens(): void
    {
        foreach (['success', 'warning', 'error', 'info'] as $variant) {
            $html = Blade::render('<x-ui.badge :variant="$variant" dot>Test</x-ui.badge>', ['variant' => $variant]);

            $this->assertStringContainsString("text-badge-{$variant}", $html);
            $this->assertStringContainsString("bg-badge-{$variant}/10", $html);
        }
    }
}
