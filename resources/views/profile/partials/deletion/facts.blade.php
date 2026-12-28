{{--
    What deleting the account does. One source for the profile section, the dialog and the confirmation page.
    $level: heading tag of the two lists (h2 or h3). $sharedAccount: the account also exists at other companies.
--}}
<div class="space-y-3 text-sm text-gray-700">
    <div>
        <{{ $level }} class="font-semibold text-gray-800 mb-1">{{ __('profile.deletion.facts.removed_heading') }}</{{ $level }}>
        <ul class="list-disc pl-5 space-y-1">
            <li>{{ __('profile.deletion.facts.removed_contact') }}</li>
            <li>{{ __('profile.deletion.facts.removed_company') }}</li>
            <li>{{ \App\Support\TenantFeature::active('vehicles') ? __('profile.deletion.facts.removed_addresses_vehicles') : __('profile.deletion.facts.removed_addresses') }}</li>
            <li>{{ __('profile.deletion.facts.removed_consents') }}</li>
        </ul>
    </div>

    <div>
        <{{ $level }} class="font-semibold text-gray-800 mb-1">{{ __('profile.deletion.facts.kept_heading') }}</{{ $level }}>
        <ul class="list-disc pl-5 space-y-1">
            <li>{{ __('profile.deletion.facts.kept_records') }}</li>
            <li>{{ __('profile.deletion.facts.kept_suppression') }}</li>
            <li>{{ __('profile.deletion.facts.kept_log') }}</li>
        </ul>
    </div>

    <p>{{ __('profile.deletion.facts.no_login') }}</p>

    @if($sharedAccount)
        @include('profile.partials.deletion.shared-account')
    @endif

    <p class="font-semibold text-red-700">{{ __('profile.deletion.facts.irreversible') }}</p>
</div>
