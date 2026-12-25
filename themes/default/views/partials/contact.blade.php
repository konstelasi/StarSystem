{{-- How to reach the business, from the Website page. Nothing when the owner gave none. --}}
@php
    $details = array_filter($business ?? []);
@endphp
@if ($details !== [])
    <address class="contact">
        @isset($details['address'])
            <p class="multiline">{{ $details['address'] }}</p>
        @endisset
        @if (isset($details['phone']) || isset($details['email']))
            <div>
                @isset($details['phone'])
                    <p>@if ($business['phone_url'] !== '')<a href="{{ $business['phone_url'] }}">{{ $details['phone'] }}</a>@else{{ $details['phone'] }}@endif</p>
                @endisset
                @isset($details['email'])
                    <p>@if ($business['email_url'] !== '')<a href="{{ $business['email_url'] }}">{{ $details['email'] }}</a>@else{{ $details['email'] }}@endif</p>
                @endisset
            </div>
        @endif
        @isset($details['hours'])
            <p><span class="contact-label">{{ __('Opening hours', [], $site['locale']) }}</span> <span class="multiline">{{ $details['hours'] }}</span></p>
        @endisset
        @isset($details['links'])
            <ul>
                @foreach ($details['links'] as $link)
                    <li><a href="{{ $link['url'] }}" rel="me">{{ $link['label'] }}</a></li>
                @endforeach
            </ul>
        @endisset
    </address>
@endif
