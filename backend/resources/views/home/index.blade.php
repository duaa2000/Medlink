@extends('layouts.home')

@section('content')
    <div class="ml-page">
        @include('home.partials.header')
        @include('home.partials.hero')
        @include('home.partials.doctors')
        @include('home.partials.benefits')
        @include('home.partials.services')
        @include('home.partials.vision')
        @include('home.partials.join')
        @include('home.partials.contact')
        @include('home.partials.footer')
    </div>
@endsection
