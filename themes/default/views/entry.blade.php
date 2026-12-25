@extends('theme::layout')

@section('content')
    @include('theme::partials.entry')
    {{-- A block that holds the form leaves only a marker in $contact, and nothing goes beside that. --}}
    @if (str_contains((string) $contact, 'id="contact-form"'))
        @include('theme::partials.form-beside', ['form' => $contact])
    @else
        {{ $contact }}
    @endif
@endsection
