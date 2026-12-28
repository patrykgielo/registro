{{-- $label: text of the button. --}}
<form action="{{ route('profile.delete.cancel') }}" method="POST">
    @csrf
    <button type="submit"
            class="min-h-11 w-full sm:w-auto px-4 py-2 bg-white text-gray-800 border border-gray-300 font-medium rounded-lg hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand">
        {{ $label }}
    </button>
</form>
