@extends('profile.layout')

@section('profile-content')
    @include('profile.partials.tab-security')

    {{-- Inside the section: anything outside it is printed before <!DOCTYPE html>. --}}
    @includeWhen($deletion['state'] === 'available', 'profile.modals.delete-account')
    @include('profile.modals.change-email')
@endsection
