<?php

declare(strict_types=1);

namespace App\Support\Inquiries;

use App\Models\Organization;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/** Caps the company notices per organization and per stack, see config/inquiries.php. */
final class InquiryNoticeBudget
{
    public function take(Organization $organization): bool
    {
        $caps = config('inquiries.notice_caps');

        // The company's own windows come first, so a capped company spends none of the stack's.
        $windows = [
            "org:{$organization->id}:hour" => [$caps['organization_per_hour'], 3600],
            "org:{$organization->id}:day" => [$caps['organization_per_day'], 86400],
            'stack:hour' => [$caps['stack_per_hour'], 3600],
            'stack:day' => [$caps['stack_per_day'], 86400],
        ];

        foreach ($windows as $window => [$max, $seconds]) {
            $key = 'inquiry-notice:'.$window;

            if (RateLimiter::hit($key, $seconds) <= $max) {
                continue;
            }

            if (Cache::add($key.':logged', true, max(1, RateLimiter::availableIn($key)))) {
                Log::warning('Inquiry notices capped; the inquiries are saved and listed in the panel', [
                    'organization_id' => $organization->id,
                    'window' => $window,
                ]);
            }

            return false;
        }

        return true;
    }
}
