{{-- How to reach the business, from the Site page. Nothing when the owner gave none. --}}
@php
    $contact = array_filter($business ?? []);
@endphp
@if ($contact !== [])
    <address class="contact">
        @isset($contact['address'])
            <p class="multiline">{{ $contact['address'] }}</p>
        @endisset
        @isset($contact['phone'])
            <p>@if ($business['phone_url'] !== '')<a href="{{ $business['phone_url'] }}">{{ $contact['phone'] }}</a>@else{{ $contact['phone'] }}@endif</p>
        @endisset
        @isset($contact['email'])
            <p>@if ($business['email_url'] !== '')<a href="{{ $business['email_url'] }}">{{ $contact['email'] }}</a>@else{{ $contact['email'] }}@endif</p>
        @endisset
        @isset($contact['hours'])
            <p><span class="contact-label">{{ __('Opening hours', [], $site['locale']) }}</span> <span class="multiline">{{ $contact['hours'] }}</span></p>
        @endisset
        @isset($contact['links'])
            <ul>
                @foreach ($contact['links'] as $link)
                    <li><a href="{{ $link['url'] }}" rel="me">{{ $link['label'] }}</a></li>
                @endforeach
            </ul>
        @endisset
    </address>
@endif
