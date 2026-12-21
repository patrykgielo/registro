<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Organization;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\TenantFeature;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A link pointer (`type:id` from the picker, or a stored `{type, id}`) must not point at ANOTHER
 * tenant's object. It deliberately does not require the target to be visible or even to exist:
 * a page that was unpublished or deleted after the link was made must not block saving the whole
 * form (`filament-resources.md`) - that is a data-gap signal, not a validation error. The message
 * never says whether the id exists somewhere else.
 */
class LinkRefBelongsToTenant implements ValidationRule
{
    public function __construct(private readonly ?Organization $organization = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $ref = is_array($value) ? LinkRef::fromMixed($value) : LinkRef::fromKey($value);

        if ($ref === null) {
            $fail(__('rules.link_ref.foreign'));

            return;
        }

        if (! $ref->isKnown() || $ref->type === LinkRef::CATALOGUE) {
            return;
        }

        $organization = $this->organization ?? TenantFeature::currentTenant();

        if ($organization === null) {
            $fail(__('rules.link_ref.foreign'));

            return;
        }

        // Missing for this tenant is either "deleted" (a stale pointer: allowed) or "another tenant's"
        // (refused). Own and hidden targets are not missing. The check reuses what the request already
        // resolved - one query per pointer type, not one per pointer.
        if (app(LinkResolver::class)->belongsToAnotherTenant($ref, $organization)) {
            $fail(__('rules.link_ref.foreign'));
        }
    }
}
