{{-- The company switched off the branch of this cart: the customer chooses another (CartService::closedBranch()). --}}
@php($closedTitle = __('cart.branch_closed.title', ['name' => $closedBranch->name]))

{{-- A region, not an alert: it holds controls and is on the page from the start. --}}
<x-ui.alert variant="warning" role="region" :title="$closedTitle" :aria-label="$closedTitle" class="wrap-anywhere">
    <p>{{ $cart->items->isEmpty() ? __('cart.branch_closed.choose_empty') : __('cart.branch_closed.choose') }}</p>
    <ul class="mt-3 space-y-2">
        @foreach($branchChoices as $branch)
            <li>
                <form method="POST" action="{{ route('location.select') }}">
                    @csrf
                    <input type="hidden" name="location_id" value="{{ $branch->id }}">
                    <input type="hidden" name="redirect_to" value="{{ route('cart.show') }}">
                    <button
                        type="submit"
                        data-branch-choice="{{ $branch->id }}"
                        class="flex w-full min-h-11 cursor-pointer items-center justify-between gap-3 rounded-lg border border-border bg-surface-raised px-4 py-2.5 text-left
                               transition-colors duration-200 hover:border-border-strong hover:bg-surface-sunken
                               focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:ring-offset-2"
                    >
                        <span class="min-w-0">
                            <span class="block font-medium text-text-primary">{{ $branch->name }}</span>
                            @if(filled($branch->formattedAddress()))
                                <span class="block text-text-secondary">{{ $branch->formattedAddress() }}</span>
                            @endif
                        </span>
                        <x-heroicon-m-chevron-right class="h-4 w-4 shrink-0 text-text-muted" aria-hidden="true" />
                    </button>
                </form>
            </li>
        @endforeach
    </ul>
</x-ui.alert>
