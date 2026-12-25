@extends('theme::layout')

@section('content')
    @if ($entry)
        @include('theme::partials.entry')
    @else
        <h1>{{ $site['name'] }}</h1>
        <p>{{ __('Nothing has been published here yet.', [], $site['locale']) }}</p>
    @endif
    {{-- A block that holds the form leaves only a marker in $contact, and nothing goes beside that. --}}
    @if (str_contains((string) $contact, 'id="contact-form"'))
        @include('theme::partials.form-beside', ['form' => $contact])
    @else
        {{ $contact }}
    @endif
@endsection
