{{-- The contact form in $form, with the business details beside it where there are any. --}}
@if (array_filter($business ?? []) !== [])
    <div class="contact-beside">
        {{ $form }}
        @include('theme::partials.contact')
    </div>
@else
    {{ $form }}
@endif
