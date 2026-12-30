<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Models\Organization;
use App\Models\Page;
use App\Support\Settings\SettingsManager;

/**
 * The tenant's privacy policy and terms pages (Settings -> CMS), linked from the storefront footer.
 *
 * Only the organization's OWN settings rows count: a global row holds some other organization's page id and
 * must never be inherited. Whether a chosen page is linkable is decided by {@see LinkResolver}.
 */
final class LegalLinks
{
    public const PRIVACY = 'privacy_policy_page_id';

    public const TERMS = 'terms_page_id';

    /** @var list<string> setting keys of the `cms` group */
    public const KEYS = [self::PRIVACY, self::TERMS];

    public function __construct(
        private readonly SettingsManager $settings,
        private readonly LinkResolver $resolver,
    ) {}

    public function chosenPageId(string $key, Organization $organization): ?int
    {
        $value = $this->settings->getOwnForOrganization('cms.'.$key, $organization);
        $ref = LinkRef::fromMixed(['type' => LinkRef::PAGE, 'id' => $value]);

        return $ref === null ? null : (int) $ref->id;
    }

    /**
     * The chosen page only if this organization still has it: a deleted page's id would fail the settings
     * form's validation and block saving the whole tab.
     */
    public function existingPageId(string $key, Organization $organization): ?int
    {
        $id = $this->chosenPageId($key, $organization);

        if ($id === null) {
            return null;
        }

        return Page::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->whereKey($id)
            ->exists() ? $id : null;
    }

    /** The privacy policy page, when one is chosen and publicly reachable. */
    public function privacyPath(Organization $organization): ?string
    {
        $id = $this->chosenPageId(self::PRIVACY, $organization);

        return $id === null
            ? null
            : $this->resolver->resolve(new LinkRef(LinkRef::PAGE, $id), $organization)->renderablePath();
    }

    /**
     * No page query when nothing is chosen, one for both otherwise.
     *
     * @return list<array{label: string, href: string}> only publicly reachable pages
     */
    public function footer(Organization $organization): array
    {
        $refs = [];

        foreach (self::KEYS as $key) {
            $id = $this->chosenPageId($key, $organization);

            if ($id !== null) {
                $refs[$key] = new LinkRef(LinkRef::PAGE, $id);
            }
        }

        $this->resolver->warm($refs, $organization);

        $labels = [self::PRIVACY => __('storefront.footer.privacy'), self::TERMS => __('storefront.footer.terms')];
        $links = [];

        foreach ($refs as $key => $ref) {
            $href = $this->resolver->resolve($ref, $organization)->renderablePath();

            if ($href !== null) {
                $links[] = ['label' => $labels[$key], 'href' => $href];
            }
        }

        return $links;
    }
}
