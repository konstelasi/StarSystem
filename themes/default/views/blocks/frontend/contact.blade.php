{{-- $form is the whole form with its answers, as $contact is for a page without this block. --}}
@if ($form->isNotEmpty())
    @if ($block->has('title'))
        <h2>{{ $block->text('title') }}</h2>
    @endif
    @if ($block->has('text'))
        <p class="multiline">{{ $block->text('text') }}</p>
    @endif
    @include('theme::partials.form-beside', ['form' => $form])
@endif
