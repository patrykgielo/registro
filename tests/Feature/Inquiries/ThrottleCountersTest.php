<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * `throttle:N,M` without a third argument counts into one bucket per visitor, shared with every
 * other such route: browsing the catalogue used up the limit of the inquiry form.
 */
class ThrottleCountersTest extends TestCase
{
    public function test_no_application_route_uses_an_unprefixed_throttle(): void
    {
        $shared = [];

        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();

            if ($action !== 'Closure' && ! str_starts_with($action, 'App\\')) {
                continue;
            }

            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && preg_match('/(?:^throttle|ThrottleRequests):\d+,\d+$/', $middleware) === 1) {
                    $shared[] = implode('|', $route->methods()).' '.$route->uri().' '.$middleware;
                }
            }
        }

        $this->assertSame([], $shared);
    }

    /** Covers the branches the test environment does not take, such as production limits. */
    public function test_no_source_file_declares_an_unprefixed_throttle(): void
    {
        $files = array_merge(glob(base_path('routes/*.php')), glob(app_path('Http/Controllers/{,*/}*.php'), GLOB_BRACE));

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/throttle:\d+,\d+[\'"]/', file_get_contents($file), $file);
        }
    }
}
