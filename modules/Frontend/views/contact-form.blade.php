<section id="contact-form" class="contact-form">
    @if ($sent)
        <p role="status">{{ __('Thank you. Your message has been sent.', [], $locale) }}</p>
    @else
        <form method="post" action="{{ $action }}">
            @isset($problems['form'])
                <p class="contact-form-problem" role="alert">{{ $problems['form'] }}</p>
            @endisset
            <input type="hidden" name="page" value="{{ $page }}">
            @foreach ([
                'name' => ['label' => 'Name', 'type' => 'text', 'max' => 120, 'autocomplete' => 'name', 'required' => true],
                'email' => ['label' => 'Email', 'type' => 'email', 'max' => 190, 'autocomplete' => 'email', 'required' => true],
                'phone' => ['label' => 'Phone (optional)', 'type' => 'tel', 'max' => 40, 'autocomplete' => 'tel', 'required' => false],
            ] as $name => $input)
                <p>
                    <label for="contact-{{ $name }}">{{ __($input['label'], [], $locale) }}</label>
                    <input id="contact-{{ $name }}" name="{{ $name }}" type="{{ $input['type'] }}" value="{{ $typed[$name] }}" maxlength="{{ $input['max'] }}" autocomplete="{{ $input['autocomplete'] }}"@if ($input['required']) required @endif @isset($problems[$name]) aria-invalid="true" aria-describedby="contact-{{ $name }}-problem" @endisset>
                </p>
                @isset($problems[$name])
                    <p class="contact-form-problem" id="contact-{{ $name }}-problem">{{ $problems[$name] }}</p>
                @endisset
            @endforeach
            <p>
                <label for="contact-message">{{ __('Message', [], $locale) }}</label>
                {{-- The line break after the tag is dropped by the browser, so one in the text stays. --}}
                <textarea id="contact-message" name="message" rows="6" maxlength="5000" required @isset($problems['message']) aria-invalid="true" aria-describedby="contact-message-problem" @endisset>
{{ $typed['message'] }}</textarea>
            </p>
            @isset($problems['message'])
                <p class="contact-form-problem" id="contact-message-problem">{{ $problems['message'] }}</p>
            @endisset
            {{-- Out of a person's sight and reach. A program that fills in every field fills this one too. --}}
            <div aria-hidden="true" style="position:absolute;inset-inline-start:-9999px">
                <label for="contact-website">Website</label>
                <input id="contact-website" name="website" type="text" tabindex="-1" autocomplete="off">
            </div>
            <p><button type="submit"@if ($closed) disabled @endif>{{ __('Send', [], $locale) }}</button></p>
            @if ($closed)
                {{-- Only someone signed in to the admin meets this, which is in English. --}}
                <p class="contact-form-note" lang="en">This form works once the page is published.</p>
            @endif
        </form>
    @endif
    @if ($note !== '')
        <p class="contact-form-note">{{ $note }}</p>
    @endif
</section>
