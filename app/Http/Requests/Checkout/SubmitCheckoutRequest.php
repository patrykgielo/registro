<?php

declare(strict_types=1);

namespace App\Http\Requests\Checkout;

use App\Rules\ValidPolishNIP;
use App\Rules\ValidPolishPESEL;
use App\Rules\ValidPolishREGON;
use App\Services\Cart\CartService;
use App\Support\LocationContext;
use App\Support\Settings\SettingsManager;
use App\Support\TenantFeature;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * Faza 6 krok 6.4 (plan-wdrozenia.md) — merges `pickup_location_id` in
     * from the customer's OWN cart, rather than trusting it as raw client
     * input (there is no visible form field for it — see rules() below for
     * why a plain client-supplied value would be the wrong design here
     * anyway). Runs BEFORE authorize() in FormRequest's own lifecycle
     * (`validateResolved()`), but that is safe here: this route sits behind
     * the 'auth' middleware, so `auth()->user()` is already populated by the
     * time ANY FormRequest for it resolves, regardless of that ordering.
     *
     * `getOrCreateCart()` is the exact same call CheckoutController::show()/
     * submit() already make — idempotent, transaction-wrapped, safe to call
     * an extra time. Reading `->location_id` here (not calling
     * `LocationContext::selectedId()` directly) is deliberate: it validates
     * the SAME value CartService::convertToOrder() will independently
     * re-resolve from this cart a moment later (see that method's own
     * docblock), rather than two different sources of truth that could
     * disagree the instant a customer's LIVE session selection changes
     * between this request being validated and the cart being converted.
     */
    protected function prepareForValidation(): void
    {
        $org = TenantFeature::currentTenant();

        if ($org === null || ! auth()->check()) {
            // Defensive only — RequireTenant/auth middleware already guard this
            // route; failing rules() below (Rule::exists against a null-safe
            // organization_id) is the actual fail-closed backstop either way.
            return;
        }

        // The first lookup of the submit request: from here on the cart cannot be deleted as expired.
        $cart = app(CartService::class)->getOrCreateCart($org, auth()->user(), recordActivity: true);

        $this->merge(['pickup_location_id' => $cart->location_id]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $settings = app(SettingsManager::class);
        $tenantId = TenantFeature::currentTenant()?->id;

        return [
            // === COMMON (all customer types) ===
            'customer_type' => ['required', Rule::in(['natural_person', 'business'])],
            // Only whatever the tenant currently allows — NOT a static ['online','offline']
            // list. A tenant with offline disabled must not accept it even if a stale/
            // tampered client still submits it.
            'settlement_method' => ['required', Rule::in($settings->availableSettlementMethods())],
            // Faza 6 krok 6.4 — fail-closed, but ONLY for the genuinely ambiguous
            // case: `LocationContext::mustPrompt()` (2+ active locations AND nothing
            // resolved) is the exact conjunction plan-wdrozenia.md:577-582 names
            // ahead of time as the ONE place this check must live — see that
            // method's own docblock for why "zero locations" must NOT be treated
            // the same as "ambiguous" here (it would lock every tenant that has not
            // yet created a single Location row out of checkout entirely, which is
            // not this step's job to enforce). A single-location tenant's cart
            // already has `pickup_location_id` populated "for free" by
            // CartService::getOrCreateCart() stamping LocationContext::selectedId()
            // at creation — required or not, `Rule::exists` still validates it.
            //
            // Rule::exists mirrors RentalBookingController::locationIdRules()/
            // LocationSelectionController's established shape exactly
            // (organization_id + is_active scoping) — NOT the
            // ServiceAreaValidator:25-33 antipattern ("brak obszarów = wpuszczamy
            // wszystkich"). `->where('is_active', true)`: a location deactivated
            // between "added to cart" and "submits checkout" must re-reject here,
            // same posture as the availability endpoints — the alternative (silently
            // falling back to some other location) would sell pickup from a branch
            // that is closed.
            'pickup_location_id' => [
                Rule::requiredIf(fn (): bool => app(LocationContext::class)->mustPrompt()),
                'nullable',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('organization_id', $tenantId)
                    ->where('is_active', true),
            ],
            // Only compared with the real amount, never used as a price (CartService::convertToOrder()).
            'shown_total' => ['nullable', 'numeric'],
            'customer_email' => ['required', 'email', 'max:255'],
            'customer_phone' => ['required', 'string', 'max:20'],
            'terms_accepted' => ['required', 'accepted'],
            'rodo_accepted' => ['required', 'accepted'],
            'withdrawal_exclusion_accepted' => ['required', 'accepted'],
            'save_to_profile' => ['nullable', 'boolean'],

            // === NATURAL PERSON (required_if:customer_type,natural_person) ===
            'customer_first_name' => ['required_if:customer_type,natural_person', 'nullable', 'string', 'max:100'],
            'customer_last_name' => ['required_if:customer_type,natural_person', 'nullable', 'string', 'max:100'],
            // Mandatory only when the tenant opted in (checkout.pesel_required, default
            // false — see SettingsManager::isPeselRequired()). Whether required or not,
            // a value the customer DOES submit is always checksum-validated.
            'customer_pesel' => [
                Rule::requiredIf(fn (): bool => $this->input('customer_type') === 'natural_person' && $settings->isPeselRequired()),
                'nullable',
                new ValidPolishPESEL,
            ],
            'customer_street' => ['required_if:customer_type,natural_person', 'nullable', 'string', 'max:255'],
            'customer_building' => ['required_if:customer_type,natural_person', 'nullable', 'string', 'max:20'],
            'customer_apartment' => ['nullable', 'string', 'max:20'],
            'customer_city' => ['required_if:customer_type,natural_person', 'nullable', 'string', 'max:100'],
            'customer_postal_code' => ['required_if:customer_type,natural_person', 'nullable', 'string', 'max:10'],

            // === BUSINESS (required_if:customer_type,business) ===
            // For business: invoice IS always requested — company name, NIP, REGON, address required
            'invoice_company_name' => ['required_if:customer_type,business', 'nullable', 'string', 'max:255'],
            'invoice_nip' => ['required_if:customer_type,business', 'nullable', new ValidPolishNIP],
            'company_regon' => ['required_if:customer_type,business', 'nullable', new ValidPolishREGON],
            'company_krs' => ['nullable', 'string', 'max:20'],
            'company_contact_name' => ['required_if:customer_type,business', 'nullable', 'string', 'max:255'],
            'signatory_id_number' => ['required_if:customer_type,business', 'nullable', 'string', 'max:20'],
            'pickup_person_name' => ['nullable', 'string', 'max:255'],
            'pickup_person_id_number' => ['nullable', 'string', 'max:20', 'required_with:pickup_person_name'],
            'invoice_street' => ['required_if:customer_type,business', 'nullable', 'string', 'max:255'],
            'invoice_street_number' => ['required_if:customer_type,business', 'nullable', 'string', 'max:20'],
            'invoice_postal_code' => ['required_if:customer_type,business', 'nullable', 'string', 'max:10'],
            'invoice_city' => ['required_if:customer_type,business', 'nullable', 'string', 'max:100'],

            // === INVOICE (for natural_person — optional; for business always true in service) ===
            'invoice_requested' => ['nullable', 'boolean'],
        ];
    }
}
